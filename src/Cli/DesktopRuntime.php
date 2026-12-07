<?php

declare(strict_types=1);

namespace RC\Cli;

use RC\Config;
use RuntimeException;
use Throwable;

/** The GUI event loop runs in its own managed PHP process, never an HTTP Worker. */
final class DesktopRuntime
{
    public const UNIX_GUI_COMMAND = '__rcmaker_desktop';
    private const MAX_ICON_BYTES = 33554432;

    public static function enabled(): bool
    {
        if (PHP_SAPI !== 'micro') {
            return false;
        }
        $build = Config::get('desktop_build');
        return is_array($build) && ($build['mode'] ?? null) === 'desktop';
    }

    public static function windowConfig(): array
    {
        if (!extension_loaded('rcdesktop') || !class_exists(\RcDesktop\Window::class, false)) {
            throw new RuntimeException('Desktop is not supported by this executable: the rcdesktop extension is missing.');
        }
        $config = Config::get('desktop') ?? [];
        if (!is_array($config)) {
            throw new RuntimeException('config/desktop.php must return an array.');
        }
        $showOnReady = $config['show_on_ready'] ?? true;
        if (!is_bool($showOnReady)) {
            throw new RuntimeException('desktop.show_on_ready must be a boolean.');
        }
        if (PHP_OS_FAMILY === 'Windows' && $showOnReady
            && (!is_callable([\RcDesktop\Window::class, 'capabilities'])
                || !(\RcDesktop\Window::capabilities()['show_on_ready'] ?? false))) {
            throw new RuntimeException('Desktop requires a target Micro SFX with rcdesktop show_on_ready support.');
        }
        return $config;
    }

    public static function run(): int
    {
        try {
            $config = self::windowConfig();
            $build = Config::get('desktop_build');
            $url = (string)($build['url'] ?? '');
            self::waitForHttp($url);

            $defaults = [
                'title' => 'rcmaker Desktop', 'width' => 1280, 'height' => 800,
                'resizable' => true, 'maximizable' => true, 'minimizable' => true,
                'tray' => false, 'close_action' => 'exit',
            ];
            $options = array_replace($defaults, array_intersect_key($config, $defaults));
            if (PHP_OS_FAMILY === 'Windows' && ($config['show_on_ready'] ?? true)) {
                $options['show_on_ready'] = true;
            }
            if (!in_array($options['close_action'], ['exit', 'tray'], true)
                || ($options['close_action'] === 'tray' && !$options['tray'])) {
                throw new RuntimeException('Desktop close_action=tray requires tray=true.');
            }
            if (!empty($options['tray']) && !(\RcDesktop\Window::capabilities()['tray'] ?? false)) {
                throw new RuntimeException('Tray is unavailable in this rcdesktop runtime.');
            }
            $icon = self::iconPath($config, is_array($build) ? $build : []);
            if ($icon !== null) {
                $options['icon'] = $icon;
            }
            $window = new \RcDesktop\Window($options);
            $window->navigate($url);
            if (defined('RCMAKER_MACOS_DESKTOP_PATH')) {
                $window->show();
            }
            $window->run();
            return 0;
        } catch (Throwable $error) {
            self::error($error);
            return 1;
        }
    }

    /** Resolve a packaged icon first, retaining external desktop.icon behavior for older packages. */
    private static function iconPath(array $config, array $build): ?string
    {
        if (array_key_exists('icon', $build) && (PHP_OS_FAMILY !== 'Windows'
            || ($build['icon'] === 'config/desktop_icon.ico' && in_array($config['icon'] ?? null, [null, ''], true)))) {
            return self::packagedIconPath($build);
        }
        $icon = $config['icon'] ?? null;
        if (!is_string($icon) || $icon === '') {
            return null;
        }
        return Filesystem::isAbsolute($icon) ? $icon : phar_path() . '/' . ltrim($icon, '/\\');
    }

    /** Verify a build-owned icon resource and return a native filesystem path. */
    private static function packagedIconPath(array $build): string
    {
        $relative = $build['icon'] ?? null;
        if (!in_array($relative, ['config/desktop_icon.png', 'config/desktop_icon.icns', 'config/desktop_icon.ico'], true)) {
            throw new RuntimeException('Invalid packaged Desktop icon path.');
        }
        if ((PHP_OS_FAMILY === 'Linux' && $relative !== 'config/desktop_icon.png')
            || (PHP_OS_FAMILY === 'Darwin' && $relative !== 'config/desktop_icon.icns')) {
            throw new RuntimeException('Packaged Desktop icon format does not match the target platform.');
        }
        $sha256 = $build['icon_sha256'] ?? null;
        if (!is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/iD', $sha256) !== 1) {
            throw new RuntimeException('Invalid packaged Desktop icon SHA-256.');
        }
        $sha256 = strtolower($sha256);
        $extension = pathinfo($relative, PATHINFO_EXTENSION);

        if ($extension === 'icns' && PHP_OS_FAMILY === 'Darwin' && function_exists('micro_get_self_filename')) {
            $bundleIcon = self::macAppIconPath((string) micro_get_self_filename());
            if ($bundleIcon !== null) {
                self::verifiedIconContents($bundleIcon, $sha256, $extension);
                return $bundleIcon;
            }
        }

        $source = rtrim(base_path(), '/\\') . '/' . $relative;
        $contents = self::verifiedIconContents($source, $sha256, $extension);
        $directory = rtrim(runtime_path(), '/\\') . '/icons';
        Filesystem::mkdir($directory);
        $target = Filesystem::fileTarget($directory . '/' . $sha256 . '.' . $extension);
        if (self::cachedIconMatches($target, $sha256, strlen($contents))) {
            return $target;
        }

        $temporary = null;
        $stream = null;
        try {
            [$temporary, $stream] = Filesystem::temporaryFile($target, 'desktop-icon');
            Filesystem::writeToStream($stream, $contents);
            if (!fclose($stream)) {
                $stream = null;
                throw new RuntimeException('Cannot finish packaged Desktop icon cache.');
            }
            $stream = null;
            if (!self::cachedIconMatches($temporary, $sha256, strlen($contents))) {
                throw new RuntimeException('Cannot verify prepared Desktop icon cache.');
            }
            if (!self::cachedIconMatches($target, $sha256, strlen($contents))) {
                Filesystem::publishFile($temporary, $target);
                $temporary = null;
            }
            if (!self::cachedIconMatches($target, $sha256, strlen($contents))) {
                throw new RuntimeException('Cannot verify published Desktop icon cache.');
            }
            return $target;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($temporary !== null && is_file($temporary) && !Filesystem::isLinkPath($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Accept only a bounded, correctly typed image matching the immutable build digest. */
    private static function verifiedIconContents(string $path, string $sha256, string $extension): string
    {
        if (!is_file($path) || (str_starts_with($path, 'phar://') === false && Filesystem::isLinkPath($path))) {
            throw new RuntimeException('Packaged Desktop icon resource is missing or is not a regular file: ' . $path);
        }
        $size = @filesize($path);
        if ($size === false || $size < 8 || $size > self::MAX_ICON_BYTES) {
            throw new RuntimeException('Packaged Desktop icon resource has an invalid size: ' . $path);
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents) || strlen($contents) !== $size || !hash_equals($sha256, hash('sha256', $contents))) {
            throw new RuntimeException('Packaged Desktop icon resource SHA-256 mismatch: ' . $path);
        }
        if (($extension === 'png' && !str_starts_with($contents, "\x89PNG\r\n\x1a\n"))
            || ($extension === 'icns' && (substr($contents, 0, 4) !== 'icns'
                || unpack('N', substr($contents, 4, 4))[1] !== $size))
            || ($extension === 'ico' && (substr($contents, 0, 4) !== "\0\0\1\0"
                || $size < 22 || unpack('v', substr($contents, 4, 2))[1] < 1))) {
            throw new RuntimeException('Packaged Desktop icon resource has an invalid format: ' . $path);
        }
        return $contents;
    }

    /** Resolve the signed macOS bundle resource without writing beside a potentially translocated application. */
    private static function macAppIconPath(string $executable): ?string
    {
        $directory = dirname($executable);
        if (basename($directory) !== 'MacOS' || basename(dirname($directory)) !== 'Contents'
            || !str_ends_with(strtolower(dirname($directory, 2)), '.app')) {
            return null;
        }
        return dirname($directory) . '/Resources/rcmaker.icns';
    }

    /** Never reuse a modified or partially written icon cache entry. */
    private static function cachedIconMatches(string $path, string $sha256, int $size): bool
    {
        clearstatcache(true, $path);
        return is_file($path) && !Filesystem::isLinkPath($path)
            && @filesize($path) === $size && @hash_file('sha256', $path) === $sha256;
    }

    /** A successful static-page HTTP response is also a post-preload readiness check. */
    private static function waitForHttp(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'http'
            || !in_array(($parts['host'] ?? ''), ['127.0.0.1', 'localhost'], true)
            || !isset($parts['port'])) {
            throw new RuntimeException('Desktop requires a packaged loopback HTTP URL.');
        }
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => 1, 'follow_location' => 0,
            'ignore_errors' => true, 'header' => "Connection: close\r\n",
        ]]);
        $deadline = microtime(true) + 30;
        do {
            $stream = @fopen($url, 'rb', false, $context);
            if (is_resource($stream)) {
                try {
                    $meta = stream_get_meta_data($stream);
                    $status = $meta['wrapper_data'][0] ?? '';
                    if (is_string($status) && preg_match('~^HTTP/\S+\s+2\d\d(?:\s|$)~', $status)) {
                        return;
                    }
                } finally { fclose($stream); }
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Desktop static application was not ready after 30 seconds: ' . $url);
    }

    public static function error(Throwable $error): void
    {
        $directory = runtime_path() . '/logs';
        if (!is_dir($directory)) { @mkdir($directory, 0777, true); }
        @file_put_contents($directory . '/desktop.log', date('c') . ' ' . $error::class . ': ' . $error->getMessage() . "\n", FILE_APPEND | LOCK_EX);
    }
}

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
            if (isset($config['icon']) && is_string($config['icon']) && $config['icon'] !== '') {
                // Native window icons must be external files, not phar:// paths.
                $icon = $config['icon'];
                $options['icon'] = Filesystem::isAbsolute($icon) ? $icon : phar_path() . '/' . ltrim($icon, '/\\');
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

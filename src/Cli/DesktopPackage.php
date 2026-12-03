<?php

declare(strict_types=1);

namespace RC\Cli;

use RC\Config;
use RuntimeException;

/** Select an existing static application for a desktop binary without changing project configuration. */
final class DesktopPackage
{
    public static function applications(string $root): array
    {
        $config = Config::get('app') ?? [];
        $worker = Config::get('worker') ?? [];
        foreach (['enable_static_file', 'document_root', 'index_default'] as $key) {
            if (!array_key_exists($key, $config) && array_key_exists($key, $worker)) {
                $config[$key] = $worker[$key];
            }
        }
        return BuildStaticAssets::applications($root, $config);
    }

    /** An explicit app wins; otherwise prefer an app marked desktop=true, then the first static app. */
    public static function select(string $root, ?string $requested = null): array
    {
        if (Config::get('app', 'cli_frame', null, 'workerman') !== 'workerman') {
            throw new RuntimeException('Desktop packaging requires the default worker engine configured in app.cli_frame.');
        }
        $apps = self::applications($root);
        if ($apps === []) {
            throw new RuntimeException('Desktop requires at least one registered static application with an existing document_root.');
        }
        $config = Config::get('app') ?? [];
        $settings = Config::get('desktop') ?? [];
        if (!is_array($settings)) { throw new RuntimeException('config/desktop.php must return an array.'); }
        $requested = $requested ?? ($settings['app'] ?? null);
        if ($requested !== null && (!is_string($requested) || trim($requested) === '')) {
            throw new RuntimeException('Desktop application must be a non-empty registered name or null.');
        }
        if ($requested === null) {
            foreach ($apps as $name => $_) {
                if (($config['app'][$name]['desktop'] ?? false) === true) { $requested = (string)$name; break; }
            }
        }
        $name = $requested ?? (string)array_key_first($apps);
        if (!array_key_exists($name, $apps)) { throw new RuntimeException('Unknown desktop static application: ' . $name); }

        $appConfig = $config['app'][$name] ?? [];
        $appConfig = array_replace($config, is_array($appConfig) ? $appConfig : []);
        $group = trim((string)($appConfig['bind_process'] ?? ''));
        $worker = Config::get('worker') ?? [];
        $processes = Config::get('process') ?? [];
        if ($group !== '') {
            $process = $processes[$group] ?? null;
            if (!is_array($process) || strtolower(trim((string)($process['type'] ?? ''))) !== 'app') {
                throw new RuntimeException('Desktop application bind_process must reference a type=app process group.');
            }
            $listen = $process['listen'] ?? null;
            $default = (string)($process['default_app'] ?? '');
        } else {
            if (($config['start_app'] ?? true) === false) {
                throw new RuntimeException('Desktop selected the main APP, but app.start_app is disabled.');
            }
            $listen = $worker['listen'] ?? null;
            $default = (string)($config['default_app'] ?? 'index');
        }
        if (!is_string($listen) || !str_starts_with(strtolower($listen), 'http://')) {
            throw new RuntimeException('Desktop static application requires an HTTP listener in its APP process group.');
        }
        $address = parse_url($listen);
        $host = strtolower((string)($address['host'] ?? ''));
        $port = $address['port'] ?? null;
        if (!in_array($host, ['127.0.0.1', 'localhost', '0.0.0.0', '::', '[::]'], true)
            || !is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Desktop listener must use a loopback/wildcard HTTP address with an explicit port.');
        }
        $domains = array_map('strtolower', (array)($appConfig['domains'] ?? []));
        $webHost = in_array('127.0.0.1', $domains, true) ? '127.0.0.1'
            : (in_array('localhost', $domains, true) ? 'localhost' : null);
        if ($domains !== [] && $webHost === null) {
            throw new RuntimeException('Desktop static application domains must include 127.0.0.1 or localhost for its WebView URL.');
        }
        $path = '/';
        if ($domains === [] && $name !== $default) {
            $groupApps = array_filter($config['app'] ?? [], static fn($item): bool => is_array($item));
            $bound = array_filter($groupApps, static fn(array $item): bool => trim((string)($item['bind_process'] ?? '')) === $group);
            if (count($bound) > 1 && ($config['route'] ?? true) === true) {
                $path = '/' . implode('/', array_map('rawurlencode', explode('\\', $name))) . '/';
            } elseif ($group !== '' && count($bound) === 1) {
                // The sole application in a dedicated group becomes its default.
                $path = '/';
            } else {
                throw new RuntimeException('Desktop static app is not the APP group default; set default_app or a loopback domain, or enable its path route.');
            }
        }
        $rootDirectory = Filesystem::resolvePath($root);
        $directory = Filesystem::resolvePath($apps[$name]['directory']);
        if (!Filesystem::pathContains($rootDirectory, $directory) || Filesystem::pathsEqual($rootDirectory, $directory)) {
            throw new RuntimeException('Desktop static root must be a directory inside this project for packaged delivery.');
        }
        $index = ltrim((string)($appConfig['index_default'] ?? $worker['index_default'] ?? 'index.html'), '/\\');
        if ($index === '' || str_contains($index, '..') || str_contains($index, '\\') || !is_file($directory . '/' . $index)) {
            throw new RuntimeException('Desktop static application must have an accessible index file inside its document_root.');
        }
        return [
            'app' => $name,
            'url' => 'http://' . ($webHost ?? '127.0.0.1') . ':' . $port . $path,
            'index' => substr($directory, strlen(rtrim($rootDirectory, '/\\')) + 1) . '/' . $index,
        ];
    }

    /** A caller may explicitly select an unpublished local SFX; production uses ArtifactRepository. */
    public static function overrideMicro(string $root, string $arch, string $path, string $platform = 'windows'): string
    {
        if (trim($path) === '') {
            throw new RuntimeException('The Micro SFX override path is empty.');
        }
        $file = Filesystem::resolvePath($path, $root);
        if (!is_file($file) || Filesystem::isLinkPath($file)) {
            throw new RuntimeException('The selected Micro SFX must be an existing regular file.');
        }
        ArtifactBinary::assertTarget($file, $platform, $arch);
        return $file;
    }

    /** Probe the required desktop or source-encryption capability in a matching host runtime. */
    public static function verifyMicro(string $sfx, string $workDir, string $platform, string $arch, bool $sourceEncryption = false): bool
    {
        $matchesHost = $arch === ArtifactRepository::normalizeArch('auto') || ($platform === 'macos' && $arch === 'universal');
        if ($platform !== ArtifactRepository::currentPlatform() || !$matchesHost
            || !function_exists('proc_open') || !defined('STDIN')) {
            return false;
        }

        $probe = $workDir . ($sourceEncryption ? '/encryption-probe' : '/desktop-probe') . ($platform === 'windows' ? '.exe' : '');
        $payload = <<<'PHP'
<?php
if (($argv[1] ?? '') === 'php-encryption') {
    exit(extension_loaded('rcmakerbeast') ? 70 : 73);
}
if (!extension_loaded('rcdesktop') || !class_exists(\RcDesktop\Window::class, false)) {
    exit(71);
}
if (($argv[1] ?? '') === 'show_on_ready' &&
    (!is_callable([\RcDesktop\Window::class, 'capabilities']) || !(\RcDesktop\Window::capabilities()['show_on_ready'] ?? false))) {
    exit(72);
}
exit(70);
PHP;
        if ($platform === 'macos') {
            require_once __DIR__ . '/MacosMicro.php';
            $payloadPath = $probe . '.php';
            if (file_put_contents($payloadPath, $payload) !== strlen($payload)) {
                throw new RuntimeException('Cannot prepare the macOS Micro capability probe payload.');
            }
            try { MacosMicro::combine($sfx, $payloadPath, $probe); }
            finally { Filesystem::removeFile($payloadPath); }
        } else {
            $stream = fopen($probe, 'xb');
            if (!is_resource($stream)) {
                throw new RuntimeException('Cannot create the Desktop Micro capability probe.');
            }
            try {
                Filesystem::copyFileToStream($sfx, $stream);
                Filesystem::writeToStream($stream, $payload);
            } finally { fclose($stream); }
        }
        if ($platform !== 'windows' && !chmod($probe, 0700)) {
            throw new RuntimeException('Cannot set Desktop Micro capability probe permissions.');
        }

        $command = [$probe];
        if ($sourceEncryption) {
            $command[] = 'php-encryption';
        } elseif ($platform === 'windows' && (Config::get('desktop', 'show_on_ready') ?? true) === true) {
            $command[] = 'show_on_ready';
        }
        try {
            $result = @ProcessRunner::run($command, $workDir, true, 10);
        } catch (RuntimeException $error) {
            if ($platform === 'macos') {
                throw new RuntimeException('Cannot execute the signed macOS Micro capability probe.', 0, $error);
            }
            return false;
        }
        return match ($result) {
            70 => true,
            71 => throw new RuntimeException('Desktop is not supported by the selected Micro SFX: the rcdesktop extension is missing.'),
            72 => throw new RuntimeException('Desktop requires a target Micro SFX with rcdesktop show_on_ready support.'),
            73 => throw new RuntimeException('PHP source encryption requires an RCMAKER Micro runtime with the rcmakerbeast extension. Check the selected runtime package.'),
            default => $platform === 'macos'
                ? throw new RuntimeException('The signed macOS Micro capability probe failed with exit code ' . $result . '.')
                : false,
        };
    }

    /** Patch the PRIVATE output's PE subsystem before the PHAR is appended, never the source SFX. */
    public static function windowsGuiSubsystem($stream, int $sfxBytes): void
    {
        rewind($stream);
        $dos = fread($stream, 64);
        if (!is_string($dos) || strlen($dos) !== 64 || substr($dos, 0, 2) !== 'MZ') {
            throw new RuntimeException('Desktop Micro SFX is not a Windows PE executable.');
        }
        $peOffset = unpack('V', substr($dos, 60, 4))[1];
        if ($peOffset < 64 || $peOffset > $sfxBytes - 24 - 152 || fseek($stream, $peOffset) !== 0) {
            throw new RuntimeException('Desktop Micro SFX has an invalid PE header offset.');
        }
        $coff = fread($stream, 24);
        if (!is_string($coff) || strlen($coff) !== 24 || substr($coff, 0, 4) !== "PE\0\0"
            || unpack('v', substr($coff, 4, 2))[1] !== 0x8664
            || unpack('v', substr($coff, 20, 2))[1] < 152) {
            throw new RuntimeException('Desktop Micro SFX requires an unsigned x64 PE32+ image.');
        }
        $optional = $peOffset + 24;
        if (fseek($stream, $optional) !== 0 || fread($stream, 2) !== "\x0b\x02") {
            throw new RuntimeException('Desktop Micro SFX has an unsupported optional header.');
        }
        // Reject Authenticode-signed input: changing the header invalidates its signature.
        if (fseek($stream, $optional + 144) !== 0 || fread($stream, 8) !== str_repeat("\0", 8)) {
            throw new RuntimeException('Desktop Micro SFX must be unsigned before changing its GUI subsystem.');
        }
        if (fseek($stream, $optional + 68) !== 0) { throw new RuntimeException('Cannot locate PE subsystem.'); }
        $subsystem = fread($stream, 2);
        if (!in_array($subsystem, [pack('v', 2), pack('v', 3)], true)) {
            throw new RuntimeException('Desktop SFX must use the Windows GUI or console subsystem.');
        }
        if (fseek($stream, $optional + 64) !== 0 || fwrite($stream, pack('V', 0)) !== 4
            || fseek($stream, $optional + 68) !== 0 || fwrite($stream, pack('v', 2)) !== 2
            || fseek($stream, $sfxBytes) !== 0) {
            throw new RuntimeException('Cannot set Desktop PE GUI subsystem.');
        }
    }
}

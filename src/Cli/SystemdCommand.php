<?php

declare(strict_types=1);

namespace RC\Cli;

use Phar;
use RC\Config;
use RuntimeException;
use Throwable;

/** Service management runs before application workers and is retained in packaged executables. */
final class SystemdCommand
{
    public static function run(array $arguments): int
    {
        try {
            $options = self::parse($arguments);
            if ($options === null) { self::help(); return 0; }
            if (PHP_OS_FAMILY !== 'Linux') { throw new RuntimeException('systemd service management is available only on Linux.'); }
            if ($options['operation'] === 'add' && DesktopRuntime::enabled()) { throw new RuntimeException('Build a CLI executable to install a system service.'); }
            [$root, $runtime] = self::runtime();
            $engine = $options['operation'] === 'add' ? (Config::get('app', 'cli_frame') ?? 'workerman') : 'workerman';
            if ($engine === 'swoole' && Config::get('swoole', 'coroutine')) { $engine = 'swoole-coroutine'; }
            $result = SystemdService::execute($root, $options + $runtime + ['engine' => $engine],
                static function (string $message): void { fwrite(STDOUT, rtrim($message) . "\n"); });
            return $result['exit_code'] ?? 0;
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 1;
        }
    }

    private static function parse(array $arguments): ?array
    {
        if ($arguments === [] || in_array($arguments[0], ['help', '--help', '-h'], true)) { return null; }
        $operation = match (array_shift($arguments)) {
            'install' => 'add',
            'uninstall', 'remove' => 'remove',
            'status' => 'status',
            default => throw new RuntimeException('Unknown service command. Use service --help.'),
        };
        $options = ['operation' => $operation];
        for ($index = 0; $index < count($arguments); ++$index) {
            $argument = $arguments[$index];
            if (in_array($argument, ['--help', '-h'], true)) { return null; }
            if (in_array($argument, ['--now', '--dry-run', '--replace'], true)) {
                $key = substr($argument, 2);
                if (isset($options[$key]) || $operation !== 'add') { throw new RuntimeException('Invalid or repeated service option: ' . $argument); }
                $options[$key] = true;
                continue;
            }
            if (!preg_match('/\A--(name|user)(?:=(.*))?\z/D', $argument, $match)) {
                throw new RuntimeException('Unknown service option: ' . $argument);
            }
            $key = $match[1];
            if (isset($options[$key]) || ($key === 'user' && $operation !== 'add')) {
                throw new RuntimeException('Invalid or repeated service option: --' . $key);
            }
            $value = $match[2] ?? ($arguments[++$index] ?? '');
            if ($value === '' || str_starts_with($value, '--')) { throw new RuntimeException('Missing value for --' . $key); }
            $options[$key] = $value;
        }
        $options['name'] = SystemdService::name($options['name'] ?? 'rcmaker');
        return $options;
    }

    /** Micro uses the real on-disk executable even after it is moved or renamed. */
    private static function runtime(): array
    {
        $archive = class_exists(Phar::class, false) ? Phar::running(false) : '';
        if (PHP_SAPI === 'micro' || $archive !== '') {
            $path = false;
            foreach ([$archive, $_SERVER['SCRIPT_FILENAME'] ?? '', $GLOBALS['argv'][0] ?? '', PHP_BINARY] as $candidate) {
                if (is_string($candidate) && $candidate !== '' && !str_contains($candidate, '://')) {
                    $resolved = realpath($candidate);
                    if ($resolved !== false && is_file($resolved)) { $path = $resolved; break; }
                }
            }
            if ($path === false) { throw new RuntimeException('Cannot resolve the current packaged executable.'); }
            return [dirname($path), PHP_SAPI === 'micro'
                ? ['mode' => 'bin', 'binary' => $path]
                : ['mode' => 'php', 'php' => PHP_BINARY, 'entry' => $path]];
        }
        $root = defined('ROOT_PATH') ? realpath(ROOT_PATH) : false;
        if ($root === false) { throw new RuntimeException('Cannot resolve the source project directory.'); }
        return [$root, ['mode' => 'php', 'php' => PHP_BINARY, 'entry' => $root . '/index.php']];
    }

    private static function help(): void
    {
        fwrite(STDOUT, <<<'HELP'
RCMAKER Linux systemd service
  ./app.bin service install [--name=rcmaker] [--user=root] [--now] [--dry-run] [--replace]
  ./app.bin service status [--name=rcmaker]
  ./app.bin service uninstall [--name=rcmaker]

Install and uninstall require root. Installation enables startup at boot.
Use --now to also start the service, or --dry-run to print the unit.
Use --replace to update an RCMAKER service after moving or renaming its executable.
The executable directory becomes the working directory.
Source projects can use php index.php service with the same commands.

HELP);
    }
}

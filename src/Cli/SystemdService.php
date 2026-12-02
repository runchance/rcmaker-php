<?php

declare(strict_types=1);

namespace RC\Cli;

use RuntimeException;

/** Register foreground runtimes with systemd using literal paths and argument arrays. */
final class SystemdService
{
    private const SERVICE_DIRECTORY = '/etc/systemd/system';
    private const OWNER_PREFIX = '# RCMAKER service owner: ';
    private const TEMPLATE = <<<'SERVICE'
{owner}
[Unit]
Description=rcmaker {name} Service
After=network.target

[Service]
Type=simple
WorkingDirectory={workingDirectory}
ExecStart={command} start
ExecReload={kill} -{reloadSignal} $MAINPID
Environment=RCMAKER_SYSTEMD=1
User={user}
Group={group}
KillMode=mixed
KillSignal={stopSignal}
TimeoutStopSec=60
Restart=on-failure
RestartSec=3

[Install]
WantedBy=multi-user.target
SERVICE;

    /** Produce a reviewable unit without touching the filesystem or invoking systemctl. */
    public static function plan(string $rootPath, array $options): array
    {
        $name = self::name((string)($options['name'] ?? 'rcmaker'));
        $mode = (string)($options['mode'] ?? 'php');
        $user = (string)($options['user'] ?? 'root');
        $group = (string)($options['group'] ?? $user);
        foreach ([$user, $group] as $account) {
            if (!preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/D', $account)) {
                throw new RuntimeException('Invalid service user or group.');
            }
        }
        $workingDirectory = self::workingDirectory($rootPath);
        if ($mode === 'bin') {
            $executable = self::absolute((string)($options['binary'] ?? rtrim($rootPath, '/') . '/build/rcmaker.bin'));
            $command = self::quote($executable);
            $entry = null;
        } elseif ($mode === 'php') {
            $executable = self::absolute((string)($options['php'] ?? PHP_BINARY));
            $entry = self::absolute((string)($options['entry'] ?? rtrim($rootPath, '/') . '/index.php'));
            $command = self::quote($executable) . ' ' . self::quote($entry, true);
        } else {
            throw new RuntimeException('Service mode must be php or bin.');
        }
        $engine = (string)($options['engine'] ?? 'workerman');
        if (!in_array($engine, ['workerman', 'swoole', 'swoole-coroutine'], true)) {
            throw new RuntimeException('Unsupported service runtime engine.');
        }
        $kill = self::absolute((string)($options['kill'] ?? '/bin/kill'));
        $owner = self::OWNER_PREFIX . hash('sha256', $rootPath . "\0" . ($entry ?? $executable));
        $contents = strtr(self::TEMPLATE, [
            '{owner}' => $owner,
            '{name}' => $name,
            '{command}' => $command,
            '{workingDirectory}' => $workingDirectory,
            '{user}' => $user,
            '{group}' => $group,
            '{kill}' => self::quote($kill),
            '{reloadSignal}' => $engine === 'swoole-coroutine' ? 'USR2' : 'USR1',
            '{stopSignal}' => $engine === 'workerman' ? 'SIGQUIT' : 'SIGTERM',
        ]) . "\n";
        return [
            'name' => $name, 'path' => self::SERVICE_DIRECTORY . '/' . $name . '.service',
            'mode' => $mode, 'root' => $rootPath, 'executable' => $executable, 'entry' => $entry,
            'kill' => $kill, 'owner' => $owner, 'command' => $command, 'contents' => $contents,
        ];
    }

    public static function execute(string $rootPath, array $options, ?callable $output = null): array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            throw new RuntimeException('systemd service management is available only on Linux.');
        }
        $name = self::name((string)($options['name'] ?? 'rcmaker'));
        $operation = (string)($options['operation'] ?? 'add');
        if (!in_array($operation, ['add', 'remove', 'status'], true)) {
            throw new RuntimeException('Service operation must be add, remove or status.');
        }
        $rootPath = realpath($rootPath) ?: $rootPath;
        if (!is_dir($rootPath)) { throw new RuntimeException('Service working directory does not exist.'); }
        $unit = $name . '.service';
        if ($operation === 'status') {
            return ['operation' => $operation, 'name' => $name,
                'exit_code' => ProcessRunner::run(['systemctl', 'status', '--no-pager', $unit], $rootPath, true)];
        }
        $preview = ($options['dry-run'] ?? false) === true;
        if (!$preview && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
            throw new RuntimeException('systemd service management requires root privileges.');
        }
        if ($operation === 'add') {
            if (!function_exists('posix_getpwnam') || !function_exists('posix_getgrgid')) {
                throw new RuntimeException('The POSIX extension is required to resolve the service account.');
            }
            $user = (string)($options['user'] ?? 'root');
            $info = posix_getpwnam($user);
            if ($info === false) { throw new RuntimeException('Service user does not exist: ' . $user); }
            $group = posix_getgrgid($info['gid']);
            if (!is_array($group) || empty($group['name'])) { throw new RuntimeException('Cannot resolve the service user group.'); }
            $options['group'] = $group['name'];
        }
        $options['kill'] = is_executable('/bin/kill') ? '/bin/kill' : '/usr/bin/kill';
        $plan = self::plan($rootPath, $options);
        if ($operation === 'add') {
            if (!is_file($plan['executable']) || !is_executable($plan['executable'])) {
                throw new RuntimeException('Service executable does not exist or is not executable: ' . $plan['executable']);
            }
            if ($plan['entry'] !== null && !is_file($plan['entry'])) { throw new RuntimeException('Service PHP entry does not exist.'); }
            if (!is_executable($plan['kill'])) { throw new RuntimeException('The kill executable is required for service reload.'); }
        }
        if ($preview) {
            if ($operation !== 'add') { throw new RuntimeException('Service preview is available only for installation.'); }
            self::emit($output, $plan['contents']);
            return ['operation' => 'preview', 'name' => $name, 'path' => $plan['path'], 'mode' => $plan['mode']];
        }
        if (!is_dir('/run/systemd/system')) {
            throw new RuntimeException('A running systemd system manager is required.');
        }
        $path = Filesystem::fileTarget($plan['path']);
        if (is_file($path)) { self::assertOwned((string)file_get_contents($path), $plan, $operation === 'add' && ($options['replace'] ?? false) === true); }
        if ($operation === 'remove') {
            if (!is_file($path)) { throw new RuntimeException('Service file does not exist: ' . $path); }
            ProcessRunner::run(['systemctl', 'stop', $unit], $rootPath);
            ProcessRunner::run(['systemctl', 'disable', $unit], $rootPath);
            Filesystem::removeFile($path);
            ProcessRunner::run(['systemctl', 'daemon-reload'], $rootPath);
            self::emit($output, 'Service removed: ' . $unit);
            return ['operation' => 'remove', 'name' => $name, 'path' => $path];
        }
        self::publish($path, $plan['contents']);
        ProcessRunner::run(['systemctl', 'daemon-reload'], $rootPath);
        $command = ['systemctl', 'enable'];
        if (($options['now'] ?? false) === true) { $command[] = '--now'; }
        $command[] = $unit;
        ProcessRunner::run($command, $rootPath);
        self::emit($output, 'Service registered and enabled: ' . $unit
            . (($options['now'] ?? false) === true ? ' (start requested)' : ''));
        return ['operation' => 'add', 'name' => $name, 'path' => $path, 'mode' => $plan['mode']];
    }

    /** Reject unrelated services; the exact previous RC template may be upgraded in place. */
    private static function assertOwned(string $contents, array $plan, bool $replace = false): void
    {
        if (str_starts_with($contents, $plan['owner'] . "\n")) { return; }
        if ($replace && preg_match('/\A' . preg_quote(self::OWNER_PREFIX, '/') . '[0-9a-f]{64}\n/', $contents)) { return; }
        if (!str_contains($contents, self::OWNER_PREFIX)
            && str_contains("\n" . $contents, "\nDescription=rcmaker " . $plan['name'] . " Service\n")
            && str_contains("\n" . $contents, "\nWorkingDirectory=" . self::workingDirectory($plan['root']) . "\n")
            && str_contains("\n" . $contents, "\nExecStart=" . $plan['command'] . " start\n")) { return; }
        throw new RuntimeException('The existing service belongs to a different application. Choose another service name.');
    }

    private static function publish(string $path, string $contents): void
    {
        [$temporary, $stream] = Filesystem::temporaryFile($path, 'rcmaker-service');
        try {
            Filesystem::writeToStream($stream, $contents);
            if (!fflush($stream)) { throw new RuntimeException('Cannot flush the service file.'); }
            $closed = fclose($stream); $stream = null;
            if (!$closed) { throw new RuntimeException('Cannot close the service file.'); }
            if (!chmod($temporary, 0644)) { throw new RuntimeException('Cannot set service file permissions.'); }
            Filesystem::publishFile($temporary, $path);
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    public static function name(string $name): string
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,19}\z/D', $name)) { throw new RuntimeException('Invalid service name. Use 1-20 lowercase letters, digits, underscores or hyphens, starting with a letter.'); }
        return $name;
    }

    private static function absolute(string $path): string
    {
        if (!str_starts_with($path, '/') || str_contains($path, '://') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new RuntimeException('Service paths must be absolute Linux filesystem paths.');
        }
        return $path;
    }

    /** Later Exec arguments also escape systemd environment substitution. */
    private static function quote(string $value, bool $argument = false): string
    {
        $quoted = str_replace(['\\', '"', '%'], ['\\\\', '\\"', '%%'], $value);
        if ($argument) { $quoted = str_replace('$', '$$', $quoted); }
        return '"' . $quoted . '"';
    }

    private static function workingDirectory(string $path): string
    {
        self::absolute($path);
        if (preg_match('/[\x00-\x20\x7f"\\\\]/', $path)) {
            throw new RuntimeException('systemd working directory cannot contain whitespace, quotes or backslashes: ' . $path);
        }
        return str_replace('%', '%%', $path);
    }

    private static function emit(?callable $output, string $message): void
    {
        if ($output !== null) { $output($message); }
    }
}

<?php

declare(strict_types=1);

/**
 * Native macOS acceptance of portable outputs from macos-build-integration.php.
 *
 * Usage:
 *   php tests/macos-native-validation.php /path/to/macos-build-EXAMPLE/data/report.json
 *   php tests/macos-native-validation.php /path/to/macos-build-EXAMPLE
 *
 * Transfer the entire build fixture directory, including data/results, to Mac.
 * The source report may contain Windows absolute paths. These are intentionally
 * ignored. The script never signs code, installs Rosetta, changes quarantine,
 * or requests elevated permissions. All launched test processes are identified
 * by a unique marker and checked before termination.
 */

const NATIVE_EXPECTED_BODY = '<!doctype html><html><title>RCMAKER signing acceptance</title><body>RCMAKER_MACOS_PAYLOAD_OK</body></html>';
const NATIVE_REQUIRED_CASES = [
    'origin-x86_64',
    'origin-aarch64',
    'origin-universal-static',
    'encrypted-universal',
    'desktop-aarch64',
    'desktop-universal-encrypted',
];

function nativeJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

if (PHP_OS_FAMILY !== 'Darwin') {
    fwrite(STDERR, nativeJson([
        'status' => 'not_run',
        'host_os' => PHP_OS_FAMILY,
        'reason' => 'Native macOS verification requires a real Mac. This host can only perform PHP syntax checks.',
    ]));
    exit(2);
}

function nativeRequire(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Run one executable directly without a shell. Return its exit status and output,
 * enforcing a deadline and draining pipes to avoid stdout/stderr deadlocks.
 *
 * @param list<string> $command
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
function nativeCommand(array $command, int $timeoutSeconds = 15, ?string $cwd = null): array
{
    nativeRequire($command !== [], 'Empty executable command');
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = @proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Cannot start ' . $command[0]);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $exitCode = -1;
    $timedOut = false;
    $start = microtime(true);
    try {
        while (true) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            if ($out !== false) {
                $stdout .= $out;
            }
            if ($err !== false) {
                $stderr .= $err;
            }
            if (strlen($stdout) + strlen($stderr) > 2097152) {
                @proc_terminate($proc);
                throw new RuntimeException('Command output exceeds 2 MiB: ' . $command[0]);
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                $timedOut = true;
                @proc_terminate($proc);
                usleep(150000);
                if (proc_get_status($proc)['running']) {
                    @proc_terminate($proc, 9);
                }
                break;
            }
            usleep(50000);
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        if ($out !== false) {
            $stdout .= $out;
        }
        if ($err !== false) {
            $stderr .= $err;
        }
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closedExit = proc_close($proc);
    }
    if ($timedOut) {
        throw new RuntimeException('Command timed out (' . $timeoutSeconds . ' seconds): ' . $command[0]);
    }
    if ($exitCode < 0) {
        $exitCode = $closedExit;
    }
    return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @param list<string> $command */
function nativeSuccess(array $command, int $timeoutSeconds = 15, ?string $cwd = null): array
{
    $result = nativeCommand($command, $timeoutSeconds, $cwd);
    if ($result['exit_code'] !== 0) {
        throw new RuntimeException(
            'Command failed (' . $result['exit_code'] . ') '
            . implode(' ', $command) . "\n"
            . trim($result['stderr'] . "\n" . $result['stdout'])
        );
    }
    return $result;
}

function nativeReportFile(string $argument): string
{
    nativeRequire($argument !== '', 'Usage: php tests/macos-native-validation.php <report.json|data-directory|fixture-directory>');
    if (is_dir($argument)) {
        foreach ([$argument . '/report.json', $argument . '/data/report.json'] as $candidate) {
            if (is_file($candidate)) {
                $argument = $candidate;
                break;
            }
        }
    }
    $resolved = realpath($argument);
    nativeRequire($resolved !== false && is_file($resolved), 'Cannot locate build integration report: ' . $argument);
    return $resolved;
}

function nativeHashCheck(string $path, string $expected): void
{
    nativeRequire(is_file($path) && !is_link($path), 'Missing or linked build output: ' . $path);
    nativeRequire(preg_match('/^[a-f0-9]{64}$/i', $expected) === 1, 'Malformed SHA-256 in offline build report: ' . $path);
    $actual = hash_file('sha256', $path);
    nativeRequire(is_string($actual) && hash_equals(strtolower($expected), $actual), 'SHA-256 mismatch: ' . $path);
}

/** Return a canonical normalized archive-relative path and refuse traversal. */
function nativeArchivePath(string $name): string
{
    nativeRequire($name !== '' && !str_contains($name, '\\') && !str_contains($name, "\0")
        && !str_starts_with($name, '/') && !str_contains($name, '//'),
        'Unsafe ZIP entry path: ' . $name);
    $segments = [];
    foreach (explode('/', rtrim($name, '/')) as $segment) {
        nativeRequire($segment !== '.' && $segment !== '..' && $segment !== ''
            && !str_contains($segment, ':'), 'Unsafe ZIP entry component: ' . $name);
        $segments[] = $segment;
    }
    $normalized = implode('/', $segments);
    nativeRequire($normalized === 'rcmaker-desktop.app'
        || str_starts_with($normalized, 'rcmaker-desktop.app/'),
        'ZIP contains an entry outside the expected .app: ' . $name);
    return $normalized;
}

/** Check a symlink's target resolves lexically within the archived .app root. */
function nativeArchiveLink(string $entry, string $target): void
{
    nativeRequire($target !== '' && !str_contains($target, "\0")
        && !str_starts_with($target, '/') && !str_contains($target, '\\')
        && !preg_match('~^[A-Za-z]:~', $target),
        'Unsafe ZIP symbolic-link target: ' . $entry);
    $parts = explode('/', dirname($entry));
    foreach (explode('/', $target) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            nativeRequire(count($parts) > 1, 'ZIP symbolic link escapes the .app: ' . $entry);
            array_pop($parts);
        } else {
            $parts[] = $part;
        }
    }
    nativeRequire($parts[0] === 'rcmaker-desktop.app', 'Invalid ZIP symbolic link root: ' . $entry);
}

/** Validate paths before using the system's native macOS ZIP extractor. */
function nativeCheckZip(string $zipPath): void
{
    nativeRequire(class_exists(ZipArchive::class), 'PHP zip extension is needed to inspect the macOS .app ZIP');
    $zip = new ZipArchive();
    nativeRequire($zip->open($zipPath, ZipArchive::RDONLY) === true, 'Cannot open .app ZIP: ' . $zipPath);
    $seen = [];
    $totalSize = 0;
    try {
        nativeRequire($zip->numFiles > 0 && $zip->numFiles < 30000, 'Unexpected .app ZIP member count');
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            nativeRequire(is_array($stat) && is_string($stat['name'] ?? null), 'Cannot inspect .app ZIP member');
            $name = nativeArchivePath($stat['name']);
            nativeRequire(!isset($seen[$name]), 'Duplicate .app ZIP member: ' . $name);
            $seen[$name] = true;
            $totalSize += (int) ($stat['size'] ?? 0);
            nativeRequire($totalSize <= 2147483648, 'ZIP uncompressed content exceeds 2 GiB');
            if ($zip->getExternalAttributesIndex($index, $system, $attributes)
                && $system === ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0170000) === 0120000) {
                nativeRequire((int) ($stat['size'] ?? 0) <= 4096, 'ZIP symlink target is too long: ' . $name);
                $link = $zip->getFromIndex($index);
                nativeRequire(is_string($link), 'Cannot read ZIP symlink target: ' . $name);
                nativeArchiveLink($name, $link);
            }
        }
        foreach ([
            'rcmaker-desktop.app/Contents/Info.plist',
            'rcmaker-desktop.app/Contents/MacOS/rcmaker-desktop',
            'rcmaker-desktop.app/Contents/_CodeSignature/CodeResources',
        ] as $required) {
            nativeRequire(isset($seen[$required]), 'Signed .app ZIP is missing: ' . $required);
        }
    } finally {
        $zip->close();
    }
}

function nativeResolveApp(string $caseDir, string $temporary): array
{
    $archive = null;
    foreach (['rcmaker-desktop.app.zip', 'app.zip'] as $candidate) {
        $test = $caseDir . '/' . $candidate;
        if (is_file($test) && !is_link($test)) {
            $archive = $test;
            break;
        }
    }
    if ($archive !== null) {
        nativeCheckZip($archive);
        $unpack = $temporary . '/app-unpack';
        nativeRequire(@mkdir($unpack, 0700), 'Cannot create temporary ZIP extraction directory');
        nativeSuccess(['/usr/bin/ditto', '-x', '-k', $archive, $unpack], 60);
        $app = $unpack . '/rcmaker-desktop.app';
        $origin = 'zip';
    } else {
        $app = $caseDir . '/rcmaker-desktop.app';
        $origin = 'directory';
    }
    nativeRequire(is_dir($app) && !is_link($app), 'Missing macOS application: ' . $app);
    $app = realpath($app);
    nativeRequire($app !== false, 'Cannot resolve macOS application path');
    $main = $app . '/Contents/MacOS/rcmaker-desktop';
    nativeRequire(is_file($main) && !is_link($main), 'Missing real .app executable: ' . $main);
    nativeRequire(is_file($app . '/Contents/_CodeSignature/CodeResources'), 'Missing CodeResources in .app');
    nativeRequire((fileperms($main) & 0111) !== 0, 'App main executable lacks a Unix executable bit: ' . $main);
    return ['app' => $app, 'main' => $main, 'source' => $origin];
}

/** Never launch a quarantined app, which could display a Gatekeeper approval prompt. */
function nativeAssertNoQuarantine(string $path): void
{
    $result = nativeCommand(['/usr/bin/xattr', '-p', 'com.apple.quarantine', $path], 5);
    if ($result['exit_code'] === 0) {
        throw new RuntimeException('App is quarantined and launch may require a permission dialog: ' . $path);
    }
    nativeRequire($result['exit_code'] === 1, 'Cannot inspect macOS quarantine attributes: ' . $path
        . ' (' . trim($result['stderr']) . ')');
}

/** Find only process instances tied to our unique launch marker and app binary. */
function nativeOwnedProcesses(string $marker, string $executable): array
{
    $ps = nativeSuccess(['/bin/ps', '-axww', '-o', 'pid=,command='], 8);
    $pids = [];
    foreach (preg_split('/\r?\n/', $ps['stdout']) as $line) {
        if (!preg_match('/^\s*(\d+)\s+(.*)$/', $line, $match)) {
            continue;
        }
        $command = $match[2];
        if (str_contains($command, $marker)
            && str_contains($command, '--launch-window')
            && str_contains($command, $executable)) {
            $pids[] = (int) $match[1];
        }
    }
    return array_values(array_unique($pids));
}

/** Stop only the process carrying our unique marker and matching app executable. */
function nativeStopOwned(string $marker, string $executable): void
{
    $owned = nativeOwnedProcesses($marker, $executable);
    foreach ($owned as $pid) {
        if (!in_array($pid, nativeOwnedProcesses($marker, $executable), true)) {
            continue;
        }
        $kill = nativeCommand(['/bin/kill', '-TERM', (string) $pid], 5);
        nativeRequire($kill['exit_code'] === 0
            || !in_array($pid, nativeOwnedProcesses($marker, $executable), true),
            'Cannot terminate owned desktop test PID ' . $pid . ': ' . trim($kill['stderr']));
    }
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && nativeOwnedProcesses($marker, $executable) !== []) {
        usleep(150000);
    }
    foreach (nativeOwnedProcesses($marker, $executable) as $pid) {
        // Recheck ownership immediately before escalation in case a PID was reused.
        if (in_array($pid, nativeOwnedProcesses($marker, $executable), true)) {
            $kill = nativeCommand(['/bin/kill', '-KILL', (string) $pid], 5);
            nativeRequire($kill['exit_code'] === 0
                || !in_array($pid, nativeOwnedProcesses($marker, $executable), true),
                'Cannot force-stop owned desktop test PID ' . $pid . ': ' . trim($kill['stderr']));
        }
    }
    nativeRequire(nativeOwnedProcesses($marker, $executable) === [],
        'Test process remained alive after owned-process cleanup: ' . $marker);
}

function nativeLaunchApp(string $app, string $executable, string $temporary): array
{
    $marker = $temporary . '/window-' . bin2hex(random_bytes(12)) . '.json';
    nativeRequire(!file_exists($marker), 'Launch marker already exists');
    nativeAssertNoQuarantine($app);
    nativeAssertNoQuarantine($executable);
    nativeRequire(nativeOwnedProcesses($marker, $executable) === [], 'Unique launch marker is already in use');
    try {
        nativeSuccess(['/usr/bin/open', '-n', '-a', $app, '--args', '--launch-window', $marker], 15);
        $deadline = microtime(true) + 25;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(200000);
        }
        nativeRequire(is_file($marker), 'App window marker not written after open: ' . $marker);
        $bytes = file_get_contents($marker);
        nativeRequire(is_string($bytes), 'Cannot read desktop window marker');
        $result = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        nativeRequire(is_array($result) && !isset($result['error']), 'Desktop startup error: ' . ($result['error'] ?? 'bad marker JSON'));
        nativeRequire(($result['window_created'] ?? null) === true, 'Desktop fixture did not report window_created=true');
        $pid = $result['pid'] ?? null;
        nativeRequire(is_int($pid) && $pid > 0, 'Desktop fixture did not report a valid process PID');
        $owned = nativeOwnedProcesses($marker, $executable);
        nativeRequire(in_array($pid, $owned, true), 'Desktop marker PID is not a live, matching app process: ' . $pid);
        nativeSuccess(['/bin/kill', '-0', (string) $pid], 5);
        nativeRequire(($result['body'] ?? null) === NATIVE_EXPECTED_BODY, 'Desktop app returned an unexpected packaged payload');
        nativeRequire(($result['memory_limit'] ?? null) === '160M', 'Desktop app did not load its custom INI');
        return [
            'window_created' => true,
            'pid' => $pid,
            'process_alive_at_check' => true,
            'payload_verified' => true,
            'memory_limit' => $result['memory_limit'],
            'protected' => $result['protected'] ?? null,
            'beast' => $result['beast'] ?? null,
            'desktop' => $result['desktop'] ?? null,
        ];
    } finally {
        nativeStopOwned($marker, $executable);
    }
}

/**
 * Assert the JSON emitted by the packaged fixture, independently of PHAR parsing.
 * Running a temporary executable copy preserves the original SHA-256 input.
 */
function nativeRunSfx(
    string $binary,
    string $architecture,
    string $temporary,
    array $expected,
    bool $runInPlace = false
): array
{
    $copy = $binary;
    if (!$runInPlace) {
        $copy = $temporary . '/rcmaker-' . $architecture . '.bin';
        nativeRequire(@copy($binary, $copy) && @chmod($copy, 0755), 'Cannot prepare executable test copy');
        nativeRequire(hash_file('sha256', $copy) === hash_file('sha256', $binary),
            'Executable test copy differs from original build');
    }
    $command = $architecture === 'x86_64_via_rosetta'
        ? ['/usr/bin/arch', '-x86_64', $copy]
        : [$copy];
    $execution = nativeSuccess($command, 25, $temporary);
    $json = json_decode(trim($execution['stdout']), true, 512, JSON_THROW_ON_ERROR);
    nativeRequire(is_array($json), 'SFX did not output a JSON object');
    nativeRequire(str_starts_with((string) ($json['php'] ?? ''), '8.6.'), 'SFX did not execute bundled PHP 8.6');
    nativeRequire(($json['body'] ?? null) === NATIVE_EXPECTED_BODY, 'SFX packaged HTML payload differs from fixture');
    nativeRequire(($json['memory_limit'] ?? null) === '160M', 'SFX custom INI memory_limit differs from 160M');
    nativeRequire(($json['protected'] ?? null) === ($expected['static_encrypted'] ?? null),
        'SFX static resource encryption indicator differs from report');
    nativeRequire(is_bool($json['beast'] ?? null)
        && (!(bool) $expected['encrypted'] || $json['beast'] === true),
        'SFX encrypted build has no rcmakerbeast extension');
    nativeRequire(($json['desktop'] ?? null) === ($expected['desktop'] ?? null),
        'SFX rcdesktop extension indicator differs from build mode');
    nativeRequire(is_int($json['pid'] ?? null) && $json['pid'] > 0,
        'SFX did not report an actual process PID');
    return [
        'php' => $json['php'],
        'payload_verified' => true,
        'memory_limit' => $json['memory_limit'],
        'protected' => $json['protected'],
        'beast' => $json['beast'],
        'desktop' => $json['desktop'],
        'pid' => $json['pid'],
    ];
}

function nativeTempDirectory(string $prefix): string
{
    $root = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . '-' . bin2hex(random_bytes(12));
    nativeRequire(@mkdir($root, 0700), 'Cannot create temporary native verification directory');
    return $root;
}

function nativeCleanup(string $root): void
{
    if ($root === '' || !is_dir($root) || is_link($root)) {
        return;
    }
    nativeRequire(str_starts_with(basename($root), 'rcmaker-native-'),
        'Refusing to clean up a non-test directory: ' . $root);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $name = $entry->getPathname();
        if ($entry->isLink() || !$entry->isDir()) {
            nativeRequire(@unlink($name), 'Cannot remove native test file: ' . $name);
        } else {
            nativeRequire(@rmdir($name), 'Cannot remove native test directory: ' . $name);
        }
    }
    nativeRequire(@rmdir($root), 'Cannot remove temporary native test root');
}

/** Save a portable verification report next to the offline data/report.json. */
function nativeSave(string $path, array $report): void
{
    $json = nativeJson($report);
    $temp = @tempnam(dirname($path), '.native-validation-');
    nativeRequire(is_string($temp), 'Cannot stage native validation result next to offline report');
    try {
        nativeRequire(file_put_contents($temp, $json) === strlen($json), 'Cannot write native validation report');
        nativeRequire(@rename($temp, $path), 'Cannot publish native validation report: ' . $path);
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
}

function nativeMain(array $arguments): int
{
    $report = [
        'status' => 'failed',
        'native_macos_execution' => 'attempted',
        'macos_version' => null,
        'host_architecture' => null,
        'rosetta_available' => null,
        'checked_at' => date(DATE_ATOM),
        'cases' => [],
        'failures' => [],
    ];
    $savePath = null;
    try {
        $report['macos_version'] = trim(nativeSuccess(['/usr/bin/sw_vers', '-productVersion'])['stdout']);
        $uname = trim(nativeSuccess(['/usr/bin/uname', '-m'])['stdout']);
        $armCapability = nativeCommand(['/usr/sbin/sysctl', '-n', 'hw.optional.arm64'], 5);
        $machine = $armCapability['exit_code'] === 0 && trim($armCapability['stdout']) === '1'
            ? 'arm64'
            : $uname;
        nativeRequire(in_array($machine, ['arm64', 'x86_64'], true), 'Unsupported Mac architecture: ' . $machine);
        $report['host_architecture'] = $machine;
        $report['uname_architecture'] = $uname;
        $rosetta = $machine === 'arm64'
            && nativeCommand(['/usr/sbin/pkgutil', '--pkg-info', 'com.apple.pkg.RosettaUpdateAuto'], 6)['exit_code'] === 0;
        $report['rosetta_available'] = $rosetta;

        $reportFile = nativeReportFile($arguments[1] ?? '');
        $source = json_decode((string) file_get_contents($reportFile), true, 512, JSON_THROW_ON_ERROR);
        nativeRequire(is_array($source) && ($source['status'] ?? null) === 'offline_checks_passed',
            'Offline integration report must have status=offline_checks_passed before native acceptance');
        nativeRequire(is_array($source['outputs'] ?? null), 'Offline report is missing outputs');
        $base = dirname($reportFile);
        $resultsRoot = $base . '/results';
        nativeRequire(is_dir($resultsRoot) && !is_link($resultsRoot),
            'The report directory must travel with its sibling results/ directory: ' . $resultsRoot);
        $report['source_report'] = $reportFile;
        $savePath = $base . '/native-validation.json';

        $outputs = $source['outputs'];
        foreach (NATIVE_REQUIRED_CASES as $requiredCase) {
            if (!is_array($outputs[$requiredCase] ?? null)) {
                $report['failures'][] = 'Offline report is missing required build case ' . $requiredCase;
            }
        }
        foreach ($outputs as $caseName => $data) {
            $item = [
                'status' => 'failed',
                'reported_architecture' => is_array($data) ? ($data['arch'] ?? null) : null,
                'checks' => [],
                'architectures' => [
                    'arm64' => ['status' => 'not_run', 'reason' => 'validation has not executed this architecture'],
                    'x86_64' => ['status' => 'not_run', 'reason' => 'validation has not executed this architecture'],
                ],
                'errors' => [],
            ];
            $temp = '';
            try {
                nativeRequire(is_string($caseName) && preg_match('/^[a-zA-Z0-9_-]+$/D', $caseName) === 1,
                    'Invalid report case name');
                nativeRequire(is_array($data), 'Invalid output metadata for ' . $caseName);
                $arch = $data['arch'] ?? null;
                nativeRequire(in_array($arch, ['x86_64', 'aarch64', 'universal'], true),
                    'Unrecognized architecture in output ' . $caseName);
                $directory = $resultsRoot . '/' . $caseName;
                nativeRequire(is_dir($directory) && !is_link($directory),
                    'Missing result directory: ' . $directory);
                $binary = $directory . '/rcmaker.bin';
                nativeHashCheck($binary, (string) ($data['sha256'] ?? ''));
                $item['checks']['sha256'] = 'passed';

                nativeSuccess(['/usr/bin/codesign', '--verify', '--strict', '--all-architectures', '--verbose=4', $binary], 20);
                $item['checks']['codesign_binary'] = 'passed';
                $temp = nativeTempDirectory('rcmaker-native-' . $caseName);
                $expected = [
                    'encrypted' => $data['encrypted'] ?? null,
                    'static_encrypted' => $data['static_encrypted'] ?? null,
                    'desktop' => str_starts_with($caseName, 'desktop-'),
                ];
                foreach (['encrypted', 'static_encrypted'] as $field) {
                    nativeRequire(is_bool($expected[$field]), 'Missing boolean ' . $field . ' in output ' . $caseName);
                }

                $hasArm64 = $arch === 'aarch64' || $arch === 'universal';
                $hasX86 = $arch === 'x86_64' || $arch === 'universal';
                if (!$hasArm64) {
                    $item['architectures']['arm64'] = [
                        'status' => 'not_run',
                        'reason' => 'The artifact does not contain an arm64 slice',
                    ];
                }
                if (!$hasX86) {
                    $item['architectures']['x86_64'] = [
                        'status' => 'not_run',
                        'reason' => 'The artifact does not contain an x86_64 slice',
                    ];
                }
                if ($hasArm64 && $machine === 'arm64') {
                    $item['architectures']['arm64'] = [
                        'status' => 'passed',
                        'result' => nativeRunSfx($binary, 'arm64', $temp, $expected),
                    ];
                } elseif ($hasArm64) {
                    $item['architectures']['arm64'] = [
                        'status' => 'not_run',
                        'reason' => 'ARM64 cannot execute on this Intel Mac',
                    ];
                }
                if ($hasX86 && $machine === 'x86_64') {
                    $item['architectures']['x86_64'] = [
                        'status' => 'passed',
                        'result' => nativeRunSfx($binary, 'x86_64', $temp, $expected),
                    ];
                } elseif ($hasX86 && $rosetta) {
                    $item['architectures']['x86_64'] = [
                        'status' => 'passed',
                        'result' => nativeRunSfx($binary, 'x86_64_via_rosetta', $temp, $expected),
                    ];
                } elseif ($hasX86) {
                    $item['architectures']['x86_64'] = [
                        'status' => 'not_run',
                        'reason' => 'Rosetta is not installed, and the script will not install it or trigger a prompt',
                    ];
                }
                $executedSfx = $item['architectures']['arm64']['status'] === 'passed'
                    || $item['architectures']['x86_64']['status'] === 'passed';
                $item['checks']['sfx_json_payload_ini_extensions'] = $executedSfx ? 'passed' : 'not_run';

                $needsApp = str_starts_with($caseName, 'desktop-');
                if ($needsApp) {
                    $appInfo = nativeResolveApp($directory, $temp);
                    $item['app_source'] = $appInfo['source'];
                    if ($caseName === 'desktop-universal-encrypted') {
                        $helper = $appInfo['app'] . '/Contents/Helpers/SignatureHelper.app';
                        nativeRequire(is_dir($helper) && !is_link($helper)
                            && is_file($helper . '/Contents/MacOS/helper')
                            && is_file($helper . '/Contents/_CodeSignature/CodeResources')
                            && file_get_contents($helper . '/Contents/Resources/marker.txt') === 'NESTED_SIGNING_RESOURCE',
                            'Universal desktop fixture is missing its signed nested helper.app');
                        $item['checks']['nested_helper_present'] = 'passed';
                    }
                    nativeSuccess(['/usr/bin/codesign', '--verify', '--strict', '--all-architectures', '--verbose=4', $appInfo['main']], 20);
                    $item['checks']['codesign_app_executable'] = 'passed';
                    nativeSuccess(['/usr/bin/codesign', '--verify', '--deep', '--strict', '--all-architectures', '--verbose=4', $appInfo['app']], 25);
                    $item['checks']['codesign_app_bundle_deep'] = 'passed';
                    $appRunArch = $machine === 'arm64'
                        ? ($hasArm64 ? 'arm64' : ($hasX86 && $rosetta ? 'x86_64_via_rosetta' : null))
                        : ($hasX86 ? 'x86_64' : null);
                    if ($appRunArch === null) {
                        $item['app_executable_json'] = [
                            'status' => 'not_run',
                            'reason' => 'The app has no architecture executable on this Mac',
                        ];
                        $item['checks']['app_main_sfx_json_payload_ini_extensions'] = 'not_run';
                        $item['window'] = [
                            'status' => 'not_run',
                            'reason' => 'The app has no architecture executable on this Mac',
                        ];
                        $item['checks']['open_window_created_pid_alive_and_stopped'] = 'not_run';
                    } else {
                        nativeAssertNoQuarantine($appInfo['app']);
                        nativeAssertNoQuarantine($appInfo['main']);
                        $item['app_executable_json'] = nativeRunSfx(
                            $appInfo['main'], $appRunArch, $temp, $expected, true
                        );
                        $item['checks']['app_main_sfx_json_payload_ini_extensions'] = 'passed';
                        $item['window'] = nativeLaunchApp($appInfo['app'], $appInfo['main'], $temp);
                        nativeRequire(($item['window']['protected'] ?? null) === $expected['static_encrypted']
                            && ($item['window']['desktop'] ?? null) === true
                            && (!(bool) $expected['encrypted'] || ($item['window']['beast'] ?? null) === true),
                            'App window marker reports incorrect encryption or extension state');
                        $item['checks']['open_window_created_pid_alive_and_stopped'] = 'passed';
                    }
                }
                $item['status'] = 'passed';
            } catch (Throwable $error) {
                $item['errors'][] = $error->getMessage();
                $report['failures'][] = $caseName . ': ' . $error->getMessage();
            } finally {
                if ($temp !== '') {
                    try {
                        nativeCleanup($temp);
                    } catch (Throwable $error) {
                        $item['status'] = 'failed';
                        $item['errors'][] = 'Temporary cleanup: ' . $error->getMessage();
                        $report['failures'][] = $caseName . ' cleanup: ' . $error->getMessage();
                    }
                }
                $report['cases'][$caseName] = $item;
            }
        }
        $report['status'] = $report['failures'] === [] ? 'passed' : 'failed';
    } catch (Throwable $error) {
        $report['failures'][] = $error->getMessage();
        $report['status'] = 'failed';
    }
    if ($savePath !== null) {
        try {
            $report['output_report'] = $savePath;
            nativeSave($savePath, $report);
        } catch (Throwable $error) {
            unset($report['output_report']);
            $report['failures'][] = 'Cannot save native report: ' . $error->getMessage();
            $report['status'] = 'failed';
        }
    }
    fwrite($report['status'] === 'passed' ? STDOUT : STDERR, nativeJson($report));
    return $report['status'] === 'passed' ? 0 : 1;
}

exit(nativeMain($argv));

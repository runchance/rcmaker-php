<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Cli/MachOCodeSign.php';
require_once dirname(__DIR__) . '/src/Cli/MacosMicro.php';

use RC\Cli\MachOCodeSign;
use RC\Cli\MacosMicro;

function checkMicro(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS {$label}\n";
}

function rejectMicro(callable $action, string $label): void
{
    try {
        $action();
    } catch (RuntimeException) {
        echo "PASS {$label}\n";
        return;
    }
    throw new RuntimeException('Expected rejection for ' . $label);
}

function thinMicroFixture(int $cpu, int $subtype): string
{
    $u64 = static fn (int $value): string =>
        pack('V2', $value & 0xffffffff, ($value >> 32) & 0xffffffff);
    $nameText = str_pad('__TEXT', 16, "\0");
    $nameLink = str_pad('__LINKEDIT', 16, "\0");
    $vm = 0x100000000;
    $section = str_pad('__text', 16, "\0") . $nameText .
        $u64($vm + 512) . $u64(8) .
        pack('V8', 512, 2, 0, 0, 0, 0, 0, 0);
    $text = pack('V2', 0x19, 152) . $nameText .
        $u64($vm) . $u64(4096) . $u64(0) . $u64(4096) .
        pack('V4', 5, 5, 1, 0) . $section;
    $link = pack('V2', 0x19, 72) . $nameLink .
        $u64($vm + 4096) . $u64(0) . $u64(4096) . $u64(0) .
        pack('V4', 1, 1, 0, 0);
    $header = pack('V8', 0xfeedfacf, $cpu, $subtype,
        2, 2, strlen($text) + strlen($link), 0, 0);
    $bytes = str_pad($header . $text . $link, 512, "\0") .
        str_repeat("\x90", 8);
    return str_pad($bytes, 4096, "\0");
}

function inspectMicroPayload(string $path, string $ini, string $payload, bool $upgradedLegacy = false): void
{
    $layout = MachOCodeSign::inspect($path);
    checkMicro($layout['type'] === 'fat' && $layout['fat64'] === false,
        'Micro publishes a FAT32 executable');
    foreach ($layout['architectures'] as $slice) {
        if ($upgradedLegacy) {
            checkMicro($slice['offset'] % (1 << $slice['fat_align']) === 0 &&
                ($slice['cpu'] !== 0x0100000c ||
                    ($slice['fat_align'] === 14 && $slice['offset'] % 16384 === 0)),
                'Legacy FAT alignment upgrade is valid (cpu ' . $slice['cpu'] . ')');
        } else {
            checkMicro($slice['fat_align'] === 14 &&
                $slice['offset'] % 16384 === 0,
                'FAT architecture uses 16 KiB alignment (cpu ' . $slice['cpu'] . ')');
        }
    }
    checkMicro(MachOCodeSign::verify($path)['verified'], 'FAT signatures verify');

    $i386 = $layout['architectures'][0];
    $handle = fopen($path, 'rb');
    fseek($handle, $i386['offset'] + 4096);
    $words = unpack('N4', fread($handle, 16));
    $start = ($words[1] << 32) | $words[2];
    $limit = ($words[3] << 32) | $words[4];
    fseek($handle, $start);
    $expected = "\xfd\xf6\x69\xe6" . pack('N', strlen($ini)) . $ini . $payload;
    $actual = fread($handle, strlen($expected));
    fclose($handle);
    checkMicro($actual === $expected && $limit - $start === strlen($expected),
        'Micro metadata preserves INI and PHAR bytes');
}

function repackLegacyMicro(string $source, string $target): void
{
    $layout = MachOCodeSign::inspect($source);
    $original = file_get_contents($source);
    if ($layout['type'] !== 'fat' || $layout['fat64'] || !is_string($original)) {
        throw new RuntimeException('Legacy alignment fixture requires a FAT32 Micro');
    }
    $slices = $layout['architectures'];
    usort($slices, static fn (array $left, array $right): int => $left['offset'] <=> $right['offset']);
    $cursor = 8 + count($slices) * 20;
    $repacked = [];
    foreach ($slices as $slice) {
        $offset = intdiv($cursor + 4095, 4096) * 4096;
        $repacked[] = ['slice' => $slice, 'offset' => $offset];
        $cursor = $offset + $slice['size'];
    }
    $last = $repacked[count($repacked) - 1];
    checkMicro($last['slice']['cpu'] === 0x0100000c && $last['offset'] % 16384 !== 0,
        'Legacy ARM64 starts on a 4 KiB but not a 16 KiB boundary');
    $helper = $repacked[0];
    checkMicro($helper['slice']['cpu'] === 7, 'Legacy i386 metadata helper is first');
    $words = unpack('N4', substr($original, $helper['slice']['offset'] + 4096, 16));
    $start = ($words[1] << 32) | $words[2];
    $limit = ($words[3] << 32) | $words[4];
    $shift = $last['offset'] - $last['slice']['offset'];
    $newStart = $start + $shift;
    $newLimit = $limit + $shift;
    $metadata = pack('N4', ($newStart >> 32) & 0xffffffff, $newStart & 0xffffffff,
        ($newLimit >> 32) & 0xffffffff, $newLimit & 0xffffffff);

    $output = pack('N2', 0xcafebabe, count($repacked));
    foreach ($repacked as $entry) {
        $slice = $entry['slice'];
        $output .= pack('N5', $slice['cpu'], $slice['subtype'], $entry['offset'], $slice['size'], 12);
    }
    foreach ($repacked as $entry) {
        $slice = $entry['slice'];
        $contents = substr($original, $slice['offset'], $slice['size']);
        if ($slice['cpu'] === 7) {
            $contents = substr_replace($contents, $metadata, 4096, 16);
        }
        $output .= str_repeat("\0", $entry['offset'] - strlen($output)) . $contents;
    }
    if (file_put_contents($target, $output) !== strlen($output)) {
        throw new RuntimeException('Cannot write legacy FAT alignment fixture');
    }
}

function checkMicroGaps(string $path): void
{
    $layout = MachOCodeSign::inspect($path);
    $slices = $layout['architectures'];
    usort($slices, static fn (array $left, array $right): int => $left['offset'] <=> $right['offset']);
    $cursor = 8 + count($slices) * 20;
    foreach ($slices as $slice) {
        checkMicro($slice['offset'] >= $cursor &&
            $slice['offset'] - $cursor < (1 << $slice['fat_align']),
            'FAT gap is smaller than alignment (cpu ' . $slice['cpu'] . ')');
        $cursor = $slice['offset'] + $slice['size'];
    }
}

$directory = sys_get_temp_dir() . '/rcmaker-micro-regression-' . bin2hex(random_bytes(5));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create a private Micro regression workspace');
}

$sources = [
    'x86_64' => $directory . '/x86_64',
    'aarch64' => $directory . '/aarch64',
];
$payloadFile = $directory . '/sample.phar';
$emptyPayload = $directory . '/empty.phar';
$missing = $directory . '/missing-result';
$reserved = $directory . '/existing-empty';
$occupied = $directory . '/occupied';
$symbolic = $directory . '/symlink-result';
$legacy = $directory . '/legacy-alignment';
try {
    file_put_contents($sources['x86_64'], thinMicroFixture(0x01000007, 3));
    file_put_contents($sources['aarch64'], thinMicroFixture(0x0100000c, 0));
    file_put_contents($payloadFile, 'PHAR-FIXTURE-' . random_bytes(16));
    file_put_contents($emptyPayload, '');
    $payload = file_get_contents($payloadFile);
    $ini = "display_errors=Off\n";

    checkMicro(!file_exists($missing), 'new target starts absent');
    MacosMicro::combine($sources, $payloadFile, $missing, $ini);
    inspectMicroPayload($missing, $ini, $payload);

    repackLegacyMicro($missing, $legacy);
    $oldLayout = MachOCodeSign::inspect($legacy);
    foreach ($oldLayout['architectures'] as $slice) {
        checkMicro($slice['fat_align'] === 12 && $slice['offset'] % 4096 === 0,
            'Legacy FAT record uses 4 KiB alignment (cpu ' . $slice['cpu'] . ')');
    }
    rejectMicro(static fn () => MachOCodeSign::verify($legacy),
        'Strict verifier rejects unaligned legacy ARM64');
    $legacyOptions = ['identifier' => 'test.micro-legacy'];
    MacosMicro::resign($legacy, $legacyOptions);
    inspectMicroPayload($legacy, $ini, $payload, true);
    checkMicroGaps($legacy);
    clearstatcache(true, $legacy);
    $legacySize = filesize($legacy);
    $legacyLayout = MachOCodeSign::inspect($legacy);
    $legacyHash = hash_file('sha256', $legacy);
    MacosMicro::resign($legacy, $legacyOptions);
    inspectMicroPayload($legacy, $ini, $payload, true);
    checkMicroGaps($legacy);
    clearstatcache(true, $legacy);
    checkMicro(filesize($legacy) === $legacySize &&
        MachOCodeSign::inspect($legacy)['architectures'] === $legacyLayout['architectures'] &&
        hash_file('sha256', $legacy) === $legacyHash,
        'Repeated re-sign keeps upgraded layout, size and bytes stable');

    $specialSlots = [1 => '<plist><dict/></plist>', 3 => 'CodeResources fixture'];
    MacosMicro::resign($missing, [
        'identifier' => 'test.micro-target', 'special_slots' => $specialSlots,
    ]);
    checkMicro(MachOCodeSign::verify($missing, $specialSlots)['verified'],
        'micro re-sign accepts bundle special slots');
    inspectMicroPayload($missing, $ini, $payload);

    touch($reserved);
    MacosMicro::combine($sources['aarch64'], $payloadFile, $reserved, $ini);
    inspectMicroPayload($reserved, $ini, $payload);

    file_put_contents($occupied, 'KEEP-ME');
    rejectMicro(static fn () =>
        MacosMicro::combine($sources['aarch64'], $payloadFile, $occupied),
        'occupied target is rejected');
    checkMicro(file_get_contents($occupied) === 'KEEP-ME',
        'occupied target survives rejection');

    if (@symlink($reserved, $symbolic)) {
        rejectMicro(static fn () =>
            MacosMicro::combine($sources['aarch64'], $payloadFile, $symbolic),
            'symbolic target is rejected');
        checkMicro(is_link($symbolic), 'symbolic target survives rejection');
    }

    $failed = $directory . '/failed-missing';
    rejectMicro(static fn () =>
        MacosMicro::combine($sources['aarch64'], $emptyPayload, $failed),
        'empty payload failure before publication');
    checkMicro(!file_exists($failed) && !is_link($failed),
        'failed new target is left absent');

    $failedReserved = $directory . '/failed-empty';
    touch($failedReserved);
    rejectMicro(static fn () =>
        MacosMicro::combine($sources['aarch64'], $emptyPayload, $failedReserved),
        'failure while using reserved empty target');
    checkMicro(is_file($failedReserved) && filesize($failedReserved) === 0,
        'failed reserved empty target remains intact');
    @unlink($failedReserved);
} finally {
    foreach (array_merge(array_values($sources),
        [$payloadFile, $emptyPayload, $missing, $reserved, $occupied, $symbolic, $legacy]) as $file) {
        if (file_exists($file) || is_link($file)) {
            @unlink($file);
        }
    }
    @rmdir($directory);
}

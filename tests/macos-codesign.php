<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Cli/MachOCodeSign.php';

use RC\Cli\MachOCodeSign;

function check(bool $success, string $description): void
{
    if (!$success) {
        throw new RuntimeException($description);
    }
    echo "PASS {$description}\n";
}

function expectFailure(callable $action, string $description): void
{
    try {
        $action();
    } catch (RuntimeException) {
        echo "PASS {$description}\n";
        return;
    }
    throw new RuntimeException('Expected failure: ' . $description);
}

function integer32(int $value, bool $little): string
{
    return pack($little ? 'V' : 'N', $value);
}

function integer64(int $value, bool $little): string
{
    $lo = $value & 0xffffffff;
    $hi = ($value >> 32) & 0xffffffff;
    return $little ? pack('V2', $lo, $hi) : pack('N2', $hi, $lo);
}

function syntheticThin(bool $is64, bool $little, int $cpu, int $subtype): string
{
    $u32 = static fn (int $value): string => integer32($value, $little);
    $u64 = static fn (int $value): string => integer64($value, $little);
    $vmaddr = $is64 ? 0x100000000 : 0x1000;
    $textName = str_pad('__TEXT', 16, "\0");
    $linkName = str_pad('__LINKEDIT', 16, "\0");
    $sectionName = str_pad('__text', 16, "\0");

    if ($is64) {
        $textSection = $sectionName . $textName . $u64($vmaddr + 512) . $u64(8) .
            $u32(512) . $u32(2) . $u32(0) . $u32(0) . $u32(0) .
            $u32(0) . $u32(0) . $u32(0);
        $text = $u32(0x19) . $u32(152) . $textName .
            $u64($vmaddr) . $u64(4096) . $u64(0) . $u64(4096) .
            $u32(5) . $u32(5) . $u32(1) . $u32(0) . $textSection;
        $link = $u32(0x19) . $u32(72) . $linkName .
            $u64($vmaddr + 4096) . $u64(0) . $u64(4096) . $u64(0) .
            $u32(1) . $u32(1) . $u32(0) . $u32(0);
        $header = $u32(0xfeedfacf) . $u32($cpu) . $u32($subtype) .
            $u32(2) . $u32(2) . $u32(strlen($text) + strlen($link)) . $u32(0) . $u32(0);
    } else {
        $textSection = $sectionName . $textName . $u32($vmaddr + 512) . $u32(8) .
            $u32(512) . $u32(2) . $u32(0) . $u32(0) . $u32(0) . $u32(0) . $u32(0);
        $text = $u32(0x1) . $u32(124) . $textName .
            $u32($vmaddr) . $u32(4096) . $u32(0) . $u32(4096) .
            $u32(5) . $u32(5) . $u32(1) . $u32(0) . $textSection;
        $link = $u32(0x1) . $u32(56) . $linkName .
            $u32($vmaddr + 4096) . $u32(0) . $u32(4096) . $u32(0) .
            $u32(1) . $u32(1) . $u32(0) . $u32(0);
        $header = $u32(0xfeedface) . $u32($cpu) . $u32($subtype) .
            $u32(2) . $u32(2) . $u32(strlen($text) + strlen($link)) . $u32(0);
    }

    $contents = $header . $text . $link;
    check(strlen($contents) <= 512, 'fixture has load-command padding');
    return str_pad($contents, 512, "\0") . "\x90\x90\x90\x90\x90\x90\x90\x90" .
        str_repeat("\0", 4096 - 520);
}

function syntheticFat(array $arches, bool $is64, bool $little,
    int $alignment = 12, int $paddingPages = 0, bool $reverseTable = false): string
{
    $u32 = static fn (int $value): string => integer32($value, $little);
    $u64 = static fn (int $value): string => integer64($value, $little);
    $header = $u32($is64 ? 0xcafebabf : 0xcafebabe) . $u32(count($arches));
    $boundary = 1 << $alignment;
    $headerLength = 8 + count($arches) * ($is64 ? 32 : 20);
    $offset = intdiv($headerLength + $boundary - 1, $boundary) * $boundary + $paddingPages * $boundary;
    $contents = [];
    $records = [];
    foreach ($arches as $arch) {
        $record = $u32($arch['cpu']) . $u32($arch['subtype']);
        $record .= $is64 ? $u64($offset) . $u64(strlen($arch['bytes'])) :
            $u32($offset) . $u32(strlen($arch['bytes']));
        $records[] = $record . $u32($alignment) . ($is64 ? $u32(0) : '');
        $contents[] = ['offset' => $offset, 'bytes' => $arch['bytes']];
        $offset += strlen($arch['bytes']);
        $offset = intdiv($offset + $boundary - 1, $boundary) * $boundary + $paddingPages * $boundary;
    }
    $result = $header . implode('', $reverseTable ? array_reverse($records) : $records);
    foreach ($contents as $arch) {
        $result = str_pad($result, $arch['offset'], "\0") . $arch['bytes'];
    }
    return $result;
}

function signatureParts(string $path, int $arch = 0): array
{
    $slice = MachOCodeSign::inspect($path)['architectures'][$arch];
    $command = $slice['code_signature'];
    if ($command === null) {
        throw new RuntimeException('Fixture has no signature');
    }
    $bytes = file_get_contents($path);
    $signature = substr($bytes, $slice['offset'] + $command['dataoff'], $command['datasize']);
    $count = unpack('N', substr($signature, 8, 4))[1];
    $blobs = [];
    for ($index = 0; $index < $count; $index++) {
        $entry = 12 + $index * 8;
        $slot = unpack('N', substr($signature, $entry, 4))[1];
        $start = unpack('N', substr($signature, $entry + 4, 4))[1];
        $size = unpack('N', substr($signature, $start + 4, 4))[1];
        $blobs[$slot] = substr($signature, $start, $size);
    }
    return $blobs;
}

function linkeditVmSize(string $path): int
{
    foreach (MachOCodeSign::inspect($path)['architectures'][0]['segments'] as $segment) {
        if ($segment['name'] === '__LINKEDIT') {
            return $segment['vmsize'];
        }
    }
    throw new RuntimeException('Fixture has no __LINKEDIT');
}

$file = tempnam(sys_get_temp_dir(), 'rc-macos-test-');
if ($file === false) {
    throw new RuntimeException('Could not allocate test fixture');
}

try {
    $base64 = syntheticThin(true, true, 0x0100000c, 0);
    file_put_contents($file, $base64);
    $inspection = MachOCodeSign::inspect($file);
    check($inspection['type'] === 'thin' && $inspection['architectures'][0]['ncmds'] === 2,
        'inspect unsigned thin executable');

    $options = [
        'identifier' => 'com.example.macho-test',
        'special_slots' => [1 => '<plist>test</plist>', 3 => 'CodeResources fixture'],
        'entitlements' => '<plist><dict/></plist>',
    ];
    $signed = MachOCodeSign::sign($file, $options);
    check($signed['verified'] && $signed['architectures'][0]['cpu'] === 0x0100000c &&
        strlen($signed['architectures'][0]['cdhash']) === 40, 'sign ARM64 with special slots');
    $signedBytes = file_get_contents($file);
    $signatureOffset = $signed['architectures'][0]['signature_offset'];
    $codeDirOffset = $signatureOffset + unpack('N',
        substr($signedBytes, $signatureOffset + 16, 4))[1];
    check(unpack('N', substr($signedBytes, $codeDirOffset + 12, 4))[1] === 2 &&
        str_contains(substr($signedBytes, $signatureOffset),
            pack('N3', 0xfade0c01, 12, 0)),
        'ad-hoc flags omit linker-signed and include empty Requirements set');
    check(MachOCodeSign::verify($file, $options['special_slots'])['verified'],
        'recompute signed code page and special-slot hashes');
    check(linkeditVmSize($file) === 16384,
        'ARM64 __LINKEDIT growth uses 16 KiB VM mapping coverage');
    expectFailure(static fn () => MachOCodeSign::verify($file, [1 => 'modified']),
        'reject modified Info.plist slot');

    $initialSize = filesize($file);
    $signedAgain = MachOCodeSign::sign($file, $options);
    check($signedAgain['verified'] && filesize($file) === $initialSize,
        'replace existing terminal signature');
    $overlay = 'TEST_PAYLOAD_NOT_TO_BE_DELETED';
    file_put_contents($file, $overlay, FILE_APPEND);
    $oldOverlayOffset = strpos(file_get_contents($file), $overlay);
    $resigned = MachOCodeSign::sign($file, $options);
    check($resigned['verified'] && strpos(file_get_contents($file), $overlay) === $oldOverlayOffset,
        'preserve existing signature and subsequent overlay offsets when resigning');

    $corrupted = file_get_contents($file);
    $corrupted[512] = chr(ord($corrupted[512]) ^ 0x01);
    file_put_contents($file, $corrupted);
    expectFailure(static fn () => MachOCodeSign::verify($file, $options['special_slots']),
        'detect modified code page');

    foreach ([
        [0x0100000c, 32768],
        [0x01000007, 20480],
    ] as [$cpu, $expectedVmSize]) {
        file_put_contents($file, syntheticThin(true, true, $cpu, 0) . str_repeat('X', 20000));
        MachOCodeSign::sign($file, ['identifier' => 'test.vm-growth']);
        check(linkeditVmSize($file) === $expectedVmSize &&
            MachOCodeSign::verify($file)['verified'],
            'LINKEDIT growth past 16 KiB follows architecture-specific VM page size');
    }

    $xml = '<plist><dict><key>com.apple.security.cs.allow-jit</key><true/></dict></plist>';
    $der = "\x30\x03\x01\x01\xff";
    file_put_contents($file, syntheticThin(true, true, 0x0100000c, 0));
    $initialOptions = [
        'identifier' => 'test.preserve-entitlements',
        'entitlements' => $xml,
        'der_entitlements' => $der,
        'exec_seg_flags' => 0x41,
        'runtime_version' => 0x000e0000,
    ];
    MachOCodeSign::sign($file, $initialOptions);
    $beforeParts = signatureParts($file);
    $plan = MachOCodeSign::planLayout($file, ['identifier' => 'test.preserve-entitlements']);
    $resigned = MachOCodeSign::sign($file, ['identifier' => 'test.preserve-entitlements']);
    $afterParts = signatureParts($file);
    check($resigned['verified'] && filesize($file) === $plan['size'] &&
        $beforeParts[5] === $afterParts[5] && $beforeParts[7] === $afterParts[7],
        'resign preserves authenticated XML/DER entitlements and layout plan');
    check(unpack('N', substr($afterParts[0], 8, 4))[1] === 0x20500 &&
        unpack('N', substr($afterParts[0], 12, 4))[1] === 0x10002 &&
        integer64(0x41, false) === substr($afterParts[0], 80, 8) &&
        unpack('N', substr($afterParts[0], 88, 4))[1] === 0x000e0000,
        'resign preserves executable segment and hardened runtime flags');
    $validSignature = file_get_contents($file);
    $superStart = $resigned['architectures'][0]['signature_offset'];
    $entries = unpack('N', substr($validSignature, $superStart + 8, 4))[1];
    for ($entry = 0; $entry < $entries; $entry++) {
        $offset = $superStart + 12 + $entry * 8;
        if (unpack('N', substr($validSignature, $offset, 4))[1] === 5) {
            file_put_contents($file, substr_replace($validSignature, pack('N', 8), $offset, 4));
            expectFailure(static fn () => MachOCodeSign::planLayout(
                $file, ['identifier' => 'test.preserve-entitlements']
            ), 'reject missing XML Blob while its special-slot hash remains');
            file_put_contents($file, $validSignature);
            break;
        }
    }
    expectFailure(static fn () => MachOCodeSign::sign($file, [
        'identifier' => 'test.preserve-entitlements',
        'entitlements' => '<plist><dict/></plist>',
    ]), 'changing entitlements requires explicit execution flag decision');
    $override = [
        'identifier' => 'test.preserve-entitlements',
        'entitlements' => '<plist><dict/></plist>',
        'exec_seg_flags' => 1,
    ];
    $overridePlan = MachOCodeSign::planLayout($file, $override);
    MachOCodeSign::sign($file, $override);
    $changed = signatureParts($file);
    check(!isset($changed[7]) && isset($changed[5]) &&
        filesize($file) === $overridePlan['size'],
        'explicit XML override drops stale DER while preserving planned size');
    expectFailure(static fn () => MachOCodeSign::sign($file, [
        'identifier' => 'test.preserve-entitlements',
        'entitlements' => null, 'der_entitlements' => null,
        'exec_seg_flags' => 0x41,
    ]), 'execution privileges cannot survive removal of entitlements');
    $tampered = file_get_contents($file);
    $blobOffset = strpos($tampered, '<plist><dict/></plist>');
    check($blobOffset !== false, 'locate embedded entitlement fixture');
    $tampered[$blobOffset] = '!';
    file_put_contents($file, $tampered);
    expectFailure(static fn () => MachOCodeSign::sign($file, [
        'identifier' => 'test.preserve-entitlements',
    ]), 'reject entitlement Blob not authenticated by previous CodeDirectory');

    foreach ([
        [true, false, 0x01000007, 3],
        [false, true, 7, 3],
    ] as [$is64, $little, $cpu, $subtype]) {
        file_put_contents($file, syntheticThin($is64, $little, $cpu, $subtype));
        $signed = MachOCodeSign::sign($file, ['identifier' => 'test.other-arch']);
        check($signed['architectures'][0]['cpu'] === $cpu &&
            MachOCodeSign::verify($file)['verified'], 'sign alternate 32/64-bit endian architecture');
        if ($cpu === 0x01000007) {
            check(linkeditVmSize($file) === 4096,
                'x86_64 __LINKEDIT growth retains 4 KiB VM mapping coverage');
        }
    }

    $stub = syntheticThin(false, true, 7, 3);
    $stub = substr_replace($stub, pack('V2', 1, 124), 16, 8);
    $stub = substr_replace($stub, str_repeat("\0", 56), 28 + 124, 56);
    $metadata = integer64(4112, false) . integer64(4112, false);
    file_put_contents($file, $stub . $metadata);
    $stubResult = MachOCodeSign::sign($file, ['identifier' => 'test.i386-stub']);
    check($stubResult['verified'] && MachOCodeSign::inspect($file)['architectures'][0]['ncmds'] === 3,
        'sign minimal 32-bit x86 metadata stub by adding __LINKEDIT');
    check(substr(file_get_contents($file), 4096, 16) === $metadata,
        'preserve fixed FAT metadata fields at stub offset 0x1000');

    $slices = [
        ['cpu' => 0x0100000c, 'subtype' => 0, 'bytes' => syntheticThin(true, true, 0x0100000c, 0)],
        ['cpu' => 0x01000007, 'subtype' => 3, 'bytes' => syntheticThin(true, true, 0x01000007, 3)],
    ];
    foreach ([[false, false], [true, true], [true, false], [false, true]] as [$fat64, $little]) {
        file_put_contents($file, syntheticFat($slices, $fat64, $little));
        $fatOptions = [
            'identifier' => 'test.universal',
            'special_slots' => [1 => 'Info fixture', 3 => 'Resource fixture'],
        ];
        $planned = MachOCodeSign::planLayout($file, $fatOptions);
        $result = MachOCodeSign::sign($file, $fatOptions);
        check(count($result['architectures']) === 2 &&
            MachOCodeSign::inspect($file)['fat64'] === $fat64,
            'sign Universal FAT' . ($fat64 ? '64' : '32') . ($little ? ' LE' : ' BE'));
        $final = MachOCodeSign::inspect($file);
        check(filesize($file) === $planned['size'] &&
            $final['architectures'][0]['offset'] === $planned['architectures'][0]['offset'] &&
            $final['architectures'][1]['offset'] === $planned['architectures'][1]['offset'] &&
            $final['architectures'][1]['size'] === $planned['architectures'][1]['size'],
            'FAT final byte layout matches pre-sign plan');
        check(MachOCodeSign::verify($file, $fatOptions['special_slots'])['verified'],
            'verify both FAT slice signatures and external slots');
        $resignPlan = MachOCodeSign::planLayout($file, [
            'identifier' => 'test.universal',
            'special_slots' => [1 => 'Info fixture', 3 => 'Resource fixture', 4 => 'Application fixture'],
        ]);
        $resignResult = MachOCodeSign::sign($file, [
            'identifier' => 'test.universal',
            'special_slots' => [1 => 'Info fixture', 3 => 'Resource fixture', 4 => 'Application fixture'],
        ]);
        check($resignResult['verified'] && filesize($file) === $resignPlan['size'] &&
            MachOCodeSign::inspect($file)['architectures'][1]['offset'] === $resignPlan['architectures'][1]['offset'],
            'FAT planning tracks offset changes caused by added special slots');

        // Keep valid slice hashes but reproduce accumulated alignment padding.
        // Reverse the FAT table to exercise physical order independently.
        $signedBytes = file_get_contents($file);
        $paddedSlices = [];
        foreach (MachOCodeSign::inspect($file)['architectures'] as $slice) {
            $paddedSlices[] = [
                'cpu' => $slice['cpu'], 'subtype' => $slice['subtype'],
                'bytes' => substr($signedBytes, $slice['offset'], $slice['size']),
            ];
        }
        file_put_contents($file, syntheticFat($paddedSlices, $fat64, $little, 14, 2, true));
        expectFailure(static fn () => MachOCodeSign::verify($file),
            'strict FAT verification rejects excessive zero padding despite valid slice hashes');
        $paddedSize = filesize($file);
        foreach (['test.padding.' . str_repeat('x', 900), 'test.padding', 'test.padding'] as $identifier) {
            $options = ['identifier' => $identifier,
                'special_slots' => [1 => 'Info fixture', 3 => 'Resource fixture', 4 => 'Application fixture']];
            $plan = MachOCodeSign::planLayout($file, $options);
            MachOCodeSign::sign($file, $options);
            $layout = MachOCodeSign::inspect($file);
            $arches = $layout['architectures'];
            usort($arches, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
            $cursor = $layout['fat_header_size'];
            $bytes = file_get_contents($file);
            foreach ($arches as $slice) {
                $gap = $slice['offset'] - $cursor;
                check($gap >= 0 && $gap < 16384
                    && $slice['offset'] % 16384 === 0
                    && substr($bytes, $cursor, $gap) === str_repeat("\0", $gap),
                    're-signed FAT has only minimal zero padding, including before its first slice');
                check(substr($bytes, $slice['offset'] + 512, 8) === str_repeat("\x90", 8),
                    'compacting FAT padding preserves architecture content');
                $cursor = $slice['offset'] + $slice['size'];
            }
            check($layout['architectures'][0]['offset'] === $plan['architectures'][0]['offset']
                && $layout['architectures'][1]['offset'] === $plan['architectures'][1]['offset']
                && strlen($bytes) === $plan['size'] && strlen($bytes) < $paddedSize,
                'reversed FAT table matches compact plan after growing or shrinking its signature');
            check(MachOCodeSign::verify($file, $options['special_slots'])['verified'],
                'compact FAT retains valid code and special-slot hashes');
        }
        $stableHash = hash_file('sha256', $file);
        MachOCodeSign::sign($file, $options);
        check(hash_file('sha256', $file) === $stableHash, 'identical re-signing does not grow or change FAT');

        $badBytes = file_get_contents($file);
        $badBytes[$layout['fat_header_size']] = 'X';
        file_put_contents($file, $badBytes);
        expectFailure(static fn () => MachOCodeSign::verify($file),
            'reject nonzero FAT padding during verification');
        expectFailure(static fn () => MachOCodeSign::sign($file, $options),
            'reject nonzero FAT padding instead of dropping unrecognized data');
        check(file_get_contents($file) === $badBytes, 'rejected FAT padding repair preserves original file');
    }

    // Each FAT architecture can carry different existing entitlements and flags.
    $individualSlices = [];
    foreach ([
        [0x01000007, '<plist><dict><key>arch</key><string>x86</string></dict></plist>'],
        [0x0100000c, '<plist><dict><key>arch</key><string>arm</string></dict></plist>'],
    ] as [$cpu, $entitlements]) {
        file_put_contents($file, syntheticThin(true, true, $cpu, 0));
        MachOCodeSign::sign($file, [
            'identifier' => 'test.fat-entitlements',
            'entitlements' => $entitlements,
            'exec_seg_flags' => 0x41,
        ]);
        $individualSlices[] = [
            'cpu' => $cpu, 'subtype' => 0, 'bytes' => file_get_contents($file),
            'entitlements' => $entitlements,
        ];
    }
    file_put_contents($file, syntheticFat($individualSlices, false, false));
    $preserveOptions = [
        'identifier' => 'test.fat-entitlements',
        'special_slots' => [1 => 'Shared bundle Info.plist', 3 => 'Shared CodeResources'],
    ];
    $fatPlan = MachOCodeSign::planLayout($file, $preserveOptions);
    MachOCodeSign::sign($file, $preserveOptions);
    $fatLayout = MachOCodeSign::inspect($file);
    foreach ($individualSlices as $index => $arch) {
        $parts = signatureParts($file, $index);
        check(substr($parts[5], 8) === $arch['entitlements'] &&
            integer64(0x41, false) === substr($parts[0], 80, 8) &&
            $fatLayout['architectures'][$index]['offset'] === $fatPlan['architectures'][$index]['offset'] &&
            $fatLayout['architectures'][$index]['size'] === $fatPlan['architectures'][$index]['size'],
            'FAT architecture retains its own entitlements, execution flags and planned layout');
    }
    check(MachOCodeSign::verify($file, $preserveOptions['special_slots'])['verified'],
        'FAT per-architecture entitlements remain signature-valid');

    $metadataStub = syntheticThin(false, true, 7, 3);
    $metadataStub = substr_replace($metadataStub, pack('V2', 1, 124), 16, 8);
    $metadataStub = substr_replace($metadataStub, str_repeat("\0", 56), 28 + 124, 56);
    $metadataStub .= str_repeat("\0", 16);
    $fakePayload = 'PHAR_FIXTURE_BOUNDARY';
    $microFat = syntheticFat([
        ['cpu' => 7, 'subtype' => 3, 'bytes' => $metadataStub],
        ['cpu' => 0x01000007, 'subtype' => 3,
            'bytes' => syntheticThin(true, true, 0x01000007, 3)],
        ['cpu' => 0x0100000c, 'subtype' => 0,
            'bytes' => syntheticThin(true, true, 0x0100000c, 0) . $fakePayload],
    ], false, false);
    file_put_contents($file, $microFat);
    foreach ([
        [1 => 'Info bytes'],
        [1 => 'Info bytes', 3 => 'CodeResources bytes'],
    ] as $specialSlots) {
        $signOptions = ['identifier' => 'test.micro-fat', 'special_slots' => $specialSlots];
        $plan = MachOCodeSign::planLayout($file, $signOptions);
        $payloadStart = $plan['architectures'][2]['offset'] + 4096;
        $payloadLimit = $payloadStart + strlen($fakePayload);
        $newMetadata = integer64($payloadStart, false) . integer64($payloadLimit, false);
        $existing = file_get_contents($file);
        $before = MachOCodeSign::inspect($file);
        file_put_contents($file, substr_replace($existing, $newMetadata,
            $before['architectures'][0]['offset'] + 4096, 16));
        $result = MachOCodeSign::sign($file, $signOptions);
        $signedFat = file_get_contents($file);
        check($result['verified'] &&
            substr($signedFat, $plan['architectures'][0]['offset'] + 4096, 16) === $newMetadata &&
            substr($signedFat, $payloadStart, strlen($fakePayload)) === $fakePayload,
            'preplanned FAT Micro absolute metadata remains valid after signing');
    }

    file_put_contents($file, syntheticFat($slices, false, false) . 'GLOBAL_PHAR_PAYLOAD');
    $before = hash_file('sha256', $file);
    expectFailure(static fn () => MachOCodeSign::sign($file),
        'reject unsigned global FAT overlay');
    check(hash_file('sha256', $file) === $before, 'original FAT file preserved after rejected signing');
} finally {
    @unlink($file);
}

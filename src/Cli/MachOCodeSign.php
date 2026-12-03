<?php

declare(strict_types=1);

namespace RC\Cli;

use RuntimeException;

/**
 * Streaming, ad-hoc Mach-O code signing without a native codesign dependency.
 * Paths are signed in place through a verified temporary file in the same directory.
 */
final class MachOCodeSign
{
    private const PAGE_SIZE = 4096;
    private const HASH_SIZE = 32;
    private const CD_HEADER_SIZE = 88;
    private const LC_SEGMENT = 0x01;
    private const LC_SEGMENT_64 = 0x19;
    private const LC_CODE_SIGNATURE = 0x1d;
    private const MAX_SIGNATURE_SIZE = 67108864;

    public static function inspect(string $path): array
    {
        $handle = self::open($path, 'rb');
        try {
            return self::parse($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Predicts all architecture offsets and lengths before changing the file.
     * Callers may patch embedded absolute-offset metadata using this plan,
     * then call sign() with identical options.
     */
    public static function planLayout(string $path, array $options = []): array
    {
        $identifier = self::identifierForPath($path, $options);
        $handle = self::open($path, 'rb');
        try {
            return self::calculatePlan($handle, self::parse($handle), $identifier, $options);
        } finally {
            fclose($handle);
        }
    }

    public static function sign(string $path, array $options = []): array
    {
        $identifier = self::identifierForPath($path, $options);

        $source = self::open($path, 'rb');
        $temporary = tempnam(dirname($path), '.rcmaker-macho-');
        if ($temporary === false) {
            fclose($source);
            throw new RuntimeException('Unable to create a temporary Mach-O file');
        }
        try {
            $layout = self::parse($source);
            $plan = self::calculatePlan($source, $layout, $identifier, $options);
            if ($layout['type'] === 'thin') {
                $target = self::open($temporary, 'w+b');
                try {
                    self::copyRange($source, $target, 0, $layout['size']);
                } finally {
                    fclose($target);
                }
                self::signThinFile($temporary, $identifier, $options);
            } else {
                self::signFatFile($source, $temporary, $layout, $plan, $identifier, $options);
            }

            clearstatcache(true, $temporary);
            if (filesize($temporary) !== $plan['size']) {
                throw new RuntimeException('Signed Mach-O length differs from planned final layout');
            }

            $expected = $options['special_slots'] ?? [];
            if (!is_array($expected)) {
                throw new RuntimeException('special_slots must be an array');
            }
            $result = self::verify($temporary, $expected);
            $mode = fileperms($path);
            if ($mode !== false) {
                @chmod($temporary, $mode & 0777);
            }
            fclose($source);
            $source = null;
            if (!rename($temporary, $path)) {
                throw new RuntimeException('Unable to atomically replace Mach-O file: ' . $path);
            }
            return $result;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function identifierForPath(string $path, array $options): string
    {
        $identifier = $options['identifier'] ?? basename($path);
        if (!is_string($identifier) || $identifier === '' || str_contains($identifier, "\0")) {
            throw new RuntimeException('Mach-O identifier must be a nonempty NUL-free string');
        }
        if (strlen($identifier) > 1024) {
            throw new RuntimeException('Mach-O identifier is too long');
        }
        return $identifier;
    }

    private static function calculatePlan($handle, array $layout, string $identifier, array $options): array
    {
        if ($layout['type'] === 'fat') {
            self::validateFatPadding($handle, $layout, false);
        }
        $plans = [];
        foreach ($layout['architectures'] as $index => $slice) {
            $previous = self::readPreviousSignature($handle, $slice);
            [$slotHashes, $extraBlobs] = self::prepareSpecialSlots($options, $previous);
            $specialCount = $slotHashes === [] ? 0 : max(array_keys($slotHashes));
            $externalSize = 0;
            foreach ($extraBlobs as $blob) {
                $externalSize += strlen($blob);
            }
            $oldSignature = $slice['code_signature'];
            $terminal = $oldSignature !== null &&
                $oldSignature['dataoff'] + $oldSignature['datasize'] === $slice['size'];
            $codeLimit = self::aligned($terminal ? $oldSignature['dataoff'] : $slice['size'], 16);
            $pages = intdiv($codeLimit + self::PAGE_SIZE - 1, self::PAGE_SIZE);
            $directoryHeaderSize = self::directoryHeaderSize($previous, $options);
            $signatureSize = 12 + 8 * (1 + count($extraBlobs)) + $directoryHeaderSize +
                strlen($identifier) + 1 + $specialCount * self::HASH_SIZE +
                $pages * self::HASH_SIZE + $externalSize;
            if ($codeLimit > 0xffffffff || $signatureSize > self::MAX_SIGNATURE_SIZE ||
                $signatureSize > 0xffffffff) {
                throw new RuntimeException('Planned Mach-O signature exceeds supported size');
            }
            $alignment = $slice['fat_align'] ?? null;
            if ($alignment !== null && $slice['cpu'] === 0x0100000c) {
                // dyld maps arm64 slices using 16 KiB pages. Repair older
                // containers whose FAT records declared only 4 KiB alignment.
                $alignment = max(14, $alignment);
            }
            $plans[] = [
                'index' => $index,
                'cpu' => $slice['cpu'],
                'subtype' => $slice['subtype'],
                'old_offset' => $slice['offset'],
                'old_size' => $slice['size'],
                'offset' => $slice['offset'],
                'size' => $codeLimit + $signatureSize,
                'code_limit' => $codeLimit,
                'signature_offset' => $codeLimit,
                'signature_size' => $signatureSize,
                'fat_align' => $alignment,
            ];
        }
        if ($layout['type'] === 'thin') {
            return [
                'type' => 'thin', 'original_size' => $layout['size'],
                'size' => $plans[0]['size'], 'architectures' => $plans,
            ];
        }
        $order = array_keys($plans);
        usort($order, static fn (int $left, int $right): int =>
            $plans[$left]['old_offset'] <=> $plans[$right]['old_offset']);
        $cursor = $layout['fat_header_size'];
        foreach ($order as $index) {
            $slice = $plans[$index];
            // Rebuild alignment from the new preceding end. Old padding is
            // outside the slices and must not accumulate on each re-sign.
            $offset = self::aligned($cursor, 1 << $slice['fat_align']);
            if (!$layout['fat64'] && ($offset > 0xffffffff || $slice['size'] > 0xffffffff)) {
                throw new RuntimeException('Signed FAT32 slice exceeds 32-bit FAT offset/size');
            }
            $plans[$index]['offset'] = $offset;
            $cursor = $offset + $slice['size'];
        }
        return [
            'type' => 'fat', 'fat64' => $layout['fat64'], 'fat_endian' => $layout['fat_endian'],
            'original_size' => $layout['size'], 'size' => $cursor,
            'overlay_size' => $layout['overlay_size'], 'architectures' => $plans,
        ];
    }

    private static function validateFatPadding($handle, array $layout, bool $requireMinimal): void
    {
        $slices = $layout['architectures'];
        usort($slices, static fn (array $left, array $right): int => $left['offset'] <=> $right['offset']);
        $cursor = $layout['fat_header_size'];
        foreach ($slices as $slice) {
            $gap = $slice['offset'] - $cursor;
            if ($requireMinimal && $slice['cpu'] === 0x0100000c && $slice['offset'] % 16384 !== 0) {
                throw new RuntimeException('ARM64 FAT slice offset must be aligned to 16 KiB');
            }
            if ($requireMinimal && $gap >= (1 << $slice['fat_align'])) {
                throw new RuntimeException('FAT padding exceeds the minimum required architecture alignment');
            }
            while ($gap > 0) {
                $size = min(65536, $gap);
                $padding = self::readAt($handle, $cursor, $size);
                if (strspn($padding, "\0") !== $size) {
                    throw new RuntimeException('Nonzero data outside FAT slices cannot be discarded as alignment padding');
                }
                $cursor += $size;
                $gap -= $size;
            }
            $cursor = $slice['offset'] + $slice['size'];
        }
    }

    /**
     * $expectedSpecialSlots maps a slot number to its original unhashed bytes.
     * Info.plist (1) and CodeResources (3) are external bytes, while embedded
     * requirements/entitlements are checked against their full serialized blobs.
     */
    public static function verify(string $path, array $expectedSpecialSlots = []): array
    {
        $handle = self::open($path, 'rb');
        try {
            $layout = self::parse($handle);
            if ($layout['type'] === 'fat') {
                self::validateFatPadding($handle, $layout, true);
            }
            $results = [];
            foreach ($layout['architectures'] as $slice) {
                $results[] = self::verifySlice($handle, $slice, $expectedSpecialSlots);
            }
            if ($layout['type'] === 'fat' && $layout['overlay_size'] > 0) {
                throw new RuntimeException('FAT overlay outside all slices is not covered by code signatures ('
                    . $layout['overlay_size'] . ' bytes)');
            }
            return [
                'type' => $layout['type'],
                'architectures' => $results,
                'verified' => true,
            ];
        } finally {
            fclose($handle);
        }
    }

    private static function signThinFile(string $path, string $identifier, array $options): void
    {
        $handle = self::open($path, 'c+b');
        try {
            $slice = self::parseThin($handle, 0, self::fileLength($handle));
            $previous = self::readPreviousSignature($handle, $slice);
            $linkedit = self::findLinkedit($slice);
            if ($linkedit === null) {
                if ($slice['cpu'] !== 7 || $slice['is64'] || $slice['code_signature'] !== null) {
                    throw new RuntimeException('Mach-O has no __LINKEDIT segment for the code signature');
                }
                $linkedit = self::addStubLinkedit($handle, $slice);
                $signatureCommandOffset = $slice['header_size'] + $slice['sizeofcmds'] + 56;
            } else {
                $signatureCommandOffset = null;
            }
            $signatureCommand = $slice['code_signature'];
            if ($signatureCommand !== null && $signatureCommand['datasize'] !== 0 &&
                $signatureCommand['dataoff'] < $slice['header_size'] + $slice['sizeofcmds']) {
                throw new RuntimeException('Existing code signature overlaps Mach-O load commands');
            }
            $originalLength = $slice['size'];
            $oldSignatureWasTerminal = $signatureCommand !== null &&
                $signatureCommand['dataoff'] + $signatureCommand['datasize'] === $originalLength;
            if ($oldSignatureWasTerminal) {
                if (!ftruncate($handle, $signatureCommand['dataoff'])) {
                    throw new RuntimeException('Unable to truncate previous terminal signature');
                }
                $originalLength = $signatureCommand['dataoff'];
            }

            if ($signatureCommand === null) {
                if ($signatureCommandOffset === null) {
                    self::reserveSignatureCommand($handle, $slice);
                    $commandOffset = $slice['header_size'] + $slice['sizeofcmds'];
                } else {
                    $commandOffset = $signatureCommandOffset;
                }
            } else {
                $commandOffset = $signatureCommand['command_offset'];
            }

            $signatureOffset = self::aligned($originalLength, 16);
            if ($signatureOffset > 0xffffffff) {
                throw new RuntimeException('Mach-O signature offset exceeds LC_CODE_SIGNATURE capacity');
            }

            [$slotHashes, $extraBlobs] = self::prepareSpecialSlots($options, $previous);
            $specialCount = $slotHashes === [] ? 0 : max(array_keys($slotHashes));
            $pageCount = intdiv($signatureOffset + self::PAGE_SIZE - 1, self::PAGE_SIZE);
            $directorySize = self::directoryHeaderSize($previous, $options) + strlen($identifier) + 1 +
                $specialCount * self::HASH_SIZE + $pageCount * self::HASH_SIZE;
            $signatureSize = 12 + 8 * (1 + count($extraBlobs)) + $directorySize;
            foreach ($extraBlobs as $blob) {
                $signatureSize += strlen($blob);
            }
            if ($signatureSize > self::MAX_SIGNATURE_SIZE || $signatureSize > 0xffffffff) {
                throw new RuntimeException('Mach-O signature is too large');
            }

            $signatureEnd = $signatureOffset + $signatureSize;
            $segmentEnd = $linkedit['fileoff'] + $linkedit['filesize'];
            if ($linkedit['fileoff'] > $signatureOffset ||
                ($segmentEnd > $signatureEnd && !$oldSignatureWasTerminal)) {
                throw new RuntimeException('Invalid __LINKEDIT range for appended code signature');
            }
            $newFileSize = $signatureEnd - $linkedit['fileoff'];
            // ARM64 uses 16 KiB VM map entries. CodeDirectory hash pages stay 4 KiB.
            $vmPageSize = $slice['cpu'] === 0x0100000c ? 16384 : 4096;
            $newVmSize = max($linkedit['vmsize'], self::aligned($newFileSize, $vmPageSize));
            self::checkVmGrowth($slice, $linkedit, $newVmSize);

            $littleOrBig = $slice['endian'];
            self::writeAt($handle, $commandOffset,
                self::pack32(self::LC_CODE_SIGNATURE, $littleOrBig) .
                self::pack32(16, $littleOrBig) .
                self::pack32($signatureOffset, $littleOrBig) .
                self::pack32($signatureSize, $littleOrBig));
            $segmentCommandOffset = $linkedit['command_offset'];
            if ($slice['is64']) {
                self::writeAt($handle, $segmentCommandOffset + 32, self::pack64($newVmSize, $littleOrBig));
                self::writeAt($handle, $segmentCommandOffset + 48, self::pack64($newFileSize, $littleOrBig));
            } else {
                if ($newFileSize > 0xffffffff || $newVmSize > 0xffffffff) {
                    throw new RuntimeException('32-bit __LINKEDIT size exceeds 32-bit limits');
                }
                self::writeAt($handle, $segmentCommandOffset + 28, self::pack32($newVmSize, $littleOrBig));
                self::writeAt($handle, $segmentCommandOffset + 36, self::pack32($newFileSize, $littleOrBig));
            }

            if ($signatureOffset !== $originalLength) {
                self::writeAt($handle, $originalLength, str_repeat("\0", $signatureOffset - $originalLength));
            }
            $execSegment = self::findExecutableSegment($slice);
            $directory = self::buildCodeDirectory($handle, $identifier, $signatureOffset,
                $pageCount, $slotHashes, $specialCount,
                $execSegment['fileoff'] ?? 0, $execSegment['filesize'] ?? 0,
                $slice['filetype'] === 2, $previous, $options);
            if (strlen($directory) !== $directorySize) {
                throw new RuntimeException('Internal CodeDirectory length mismatch');
            }
            $signature = self::buildSuperBlob($directory, $extraBlobs);
            if (strlen($signature) !== $signatureSize) {
                throw new RuntimeException('Internal SuperBlob length mismatch');
            }
            self::writeAt($handle, $signatureOffset, $signature);
            if (!ftruncate($handle, $signatureEnd)) {
                throw new RuntimeException('Failed to set final Mach-O length');
            }
            fflush($handle);
        } finally {
            fclose($handle);
        }
    }

    private static function reserveSignatureCommand($handle, array $slice): void
    {
        self::reserveLoadCommands($handle, $slice, 16, 1);
    }

    private static function reserveLoadCommands($handle, array $slice, int $space, int $newCommands): void
    {
        $commandEnd = $slice['header_size'] + $slice['sizeofcmds'];
        $possibleDataStarts = [];
        foreach ($slice['segments'] as $segment) {
            if ($segment['fileoff'] > $commandEnd && $segment['filesize'] > 0) {
                $possibleDataStarts[] = $segment['fileoff'];
            }
            foreach ($segment['sections'] as $section) {
                if ($section['offset'] > $commandEnd && $section['size'] > 0 &&
                    !in_array($section['flags'] & 0xff, [1, 12, 18], true)) {
                    $possibleDataStarts[] = $section['offset'];
                }
            }
        }
        // A tiny metadata-only i386 FAT stub can have no sections at all.
        // Its first page must still contain a zero-filled load-command gap.
        if ($possibleDataStarts === [] && $slice['cpu'] === 7 && !$slice['is64']) {
            $possibleDataStarts[] = min($slice['size'], 4096);
        }
        if ($possibleDataStarts === [] || $commandEnd + $space > min($possibleDataStarts)) {
            throw new RuntimeException('Insufficient proven Mach-O header padding for LC_CODE_SIGNATURE');
        }
        if (self::readAt($handle, $slice['offset'] + $commandEnd, $space) !== str_repeat("\0", $space)) {
            throw new RuntimeException('Mach-O header padding is occupied');
        }
        $byteOrder = $slice['endian'];
        self::writeAt($handle, $slice['offset'] + 16, self::pack32($slice['ncmds'] + $newCommands, $byteOrder));
        self::writeAt($handle, $slice['offset'] + 20, self::pack32($slice['sizeofcmds'] + $space, $byteOrder));
    }

    private static function addStubLinkedit($handle, array $slice): array
    {
        self::reserveLoadCommands($handle, $slice, 72, 2);
        $lastVmEnd = 0;
        $lastFileEnd = 0;
        foreach ($slice['segments'] as $segment) {
            $lastVmEnd = max($lastVmEnd, $segment['vmaddr'] + $segment['vmsize']);
            $lastFileEnd = max($lastFileEnd, $segment['fileoff'] + $segment['filesize']);
        }
        $fileoff = intdiv($slice['size'], 4096) * 4096;
        $vmaddr = self::aligned($lastVmEnd, 4096);
        if ($fileoff < $lastFileEnd || $vmaddr > 0xffffffff - 4096) {
            throw new RuntimeException('Cannot safely append __LINKEDIT to i386 metadata stub');
        }
        $commandOffset = $slice['header_size'] + $slice['sizeofcmds'];
        $header = self::pack32(self::LC_SEGMENT, $slice['endian']) .
            self::pack32(56, $slice['endian']) . str_pad('__LINKEDIT', 16, "\0") .
            self::pack32($vmaddr, $slice['endian']) . self::pack32(0, $slice['endian']) .
            self::pack32($fileoff, $slice['endian']) . self::pack32(0, $slice['endian']) .
            self::pack32(1, $slice['endian']) . self::pack32(1, $slice['endian']) .
            self::pack32(0, $slice['endian']) . self::pack32(0, $slice['endian']);
        self::writeAt($handle, $commandOffset, $header);
        return [
            'name' => '__LINKEDIT', 'fileoff' => $fileoff, 'filesize' => 0,
            'vmaddr' => $vmaddr, 'vmsize' => 0,
            'command_offset' => $commandOffset,
        ];
    }

    /**
     * Extract only CodeDirectory-authenticated entitlement blobs and execution metadata.
     * An old certificate, requirements identity and CMS signature are never copied.
     */
    private static function readPreviousSignature($handle, array $slice): array
    {
        $command = $slice['code_signature'];
        if ($command === null || $command['datasize'] === 0) {
            return [];
        }
        $length = $command['datasize'];
        if ($length < 20 || $length > self::MAX_SIGNATURE_SIZE ||
            $command['dataoff'] + $length > $slice['size']) {
            throw new RuntimeException('Existing Mach-O signature is truncated or too large');
        }
        $signature = self::readAt($handle, $slice['offset'] + $command['dataoff'], $length);
        if (self::u32($signature, 0, 'big') !== 0xfade0cc0) {
            throw new RuntimeException('Unsupported existing Mach-O signature container');
        }
        $total = self::u32($signature, 4, 'big');
        $count = self::u32($signature, 8, 'big');
        if ($total < 20 || $total > $length || $count < 1 || $count > 256 ||
            12 + $count * 8 > $total) {
            throw new RuntimeException('Malformed existing signature SuperBlob');
        }
        $blobs = [];
        $ranges = [];
        for ($i = 0; $i < $count; $i++) {
            $entry = 12 + $i * 8;
            $slot = self::u32($signature, $entry, 'big');
            $offset = self::u32($signature, $entry + 4, 'big');
            if ($offset < 12 + $count * 8 || $offset + 8 > $total ||
                isset($blobs[$slot])) {
                throw new RuntimeException('Invalid existing signature Blob index');
            }
            $blobLength = self::u32($signature, $offset + 4, 'big');
            if ($blobLength < 8 || $blobLength > $total - $offset) {
                throw new RuntimeException('Truncated existing signature Blob');
            }
            foreach ($ranges as [$start, $end]) {
                if ($offset < $end && $offset + $blobLength > $start) {
                    throw new RuntimeException('Overlapping existing signature Blobs');
                }
            }
            $ranges[] = [$offset, $offset + $blobLength];
            if (in_array($slot, [0, 5, 7], true)) {
                $blobs[$slot] = substr($signature, $offset, $blobLength);
            }
        }
        if (!isset($blobs[0]) || strlen($blobs[0]) < 44 ||
            self::u32($blobs[0], 0, 'big') !== 0xfade0c02) {
            throw new RuntimeException('Existing signature lacks a valid CodeDirectory');
        }
        $cd = $blobs[0];
        $version = self::u32($cd, 8, 'big');
        $flags = self::u32($cd, 12, 'big');
        if ($version < 0x20001 || ($flags & ~0x30002) !== 0) {
            throw new RuntimeException('Existing CodeDirectory contains unsupported signing flags');
        }
        $previous = ['flags' => $flags];
        if ($version >= 0x20400) {
            if (strlen($cd) < 88) {
                throw new RuntimeException('Truncated existing executable segment flags');
            }
            $previous['exec_seg_flags'] = self::u64($cd, 80, 'big');
        }
        if (($flags & 0x10000) !== 0) {
            if ($version < 0x20500 || strlen($cd) < 96) {
                throw new RuntimeException('Existing hardened runtime version is missing');
            }
            $previous['runtime_version'] = self::u32($cd, 88, 'big');
        }
        if ($version >= 0x20600 &&
            (strlen($cd) < 108 || substr($cd, 96, 12) !== str_repeat("\0", 12))) {
            throw new RuntimeException('Existing CodeDirectory linkage metadata cannot be carried into ad-hoc signing');
        }
        if (!isset($blobs[5]) && !isset($blobs[7])) {
            self::rejectMissingEntitlementBlobs($cd, $blobs);
            return $previous;
        }
        $hashType = ord($cd[37]);
        $hashSize = ord($cd[36]);
        [$algorithm, $expectedSize] = match ($hashType) {
            1 => ['sha1', 20],
            2 => ['sha256', 32],
            3 => ['sha256', 20],
            4 => ['sha384', 48],
            default => throw new RuntimeException('Unsupported existing entitlement hash algorithm'),
        };
        if ($expectedSize !== $hashSize) {
            throw new RuntimeException('Existing entitlement hash size is invalid');
        }
        $hashOffset = self::u32($cd, 16, 'big');
        $nSpecial = self::u32($cd, 24, 'big');
        if ($nSpecial > 64 || $hashOffset < $nSpecial * $hashSize ||
            $hashOffset > strlen($cd)) {
            throw new RuntimeException('Invalid existing CodeDirectory special-slot layout');
        }
        self::rejectMissingEntitlementBlobs($cd, $blobs);
        foreach ([5 => ['entitlements', 0xfade7171], 7 => ['der_entitlements', 0xfade7172]] as $slot => [$name, $magic]) {
            if (!isset($blobs[$slot])) {
                continue;
            }
            $blob = $blobs[$slot];
            if (self::u32($blob, 0, 'big') !== $magic || $nSpecial < $slot) {
                throw new RuntimeException('Invalid existing ' . $name . ' Blob');
            }
            $stored = substr($cd, $hashOffset - $slot * $hashSize, $hashSize);
            $actual = substr(hash($algorithm, $blob, true), 0, $hashSize);
            if (!hash_equals($stored, $actual)) {
                throw new RuntimeException('Existing ' . $name . ' Blob hash does not match CodeDirectory');
            }
            $previous[$name] = substr($blob, 8);
        }
        return $previous;
    }

    private static function rejectMissingEntitlementBlobs(string $cd, array $blobs): void
    {
        $nSpecial = self::u32($cd, 24, 'big');
        $hashOffset = self::u32($cd, 16, 'big');
        $hashSize = ord($cd[36]);
        if ($hashSize < 1 || $hashSize > 48 || $nSpecial > 64 ||
            $hashOffset < $nSpecial * $hashSize || $hashOffset > strlen($cd)) {
            throw new RuntimeException('Invalid existing CodeDirectory special-slot layout');
        }
        foreach ([5, 7] as $slot) {
            if ($slot > $nSpecial || isset($blobs[$slot])) {
                continue;
            }
            if (substr($cd, $hashOffset - $slot * $hashSize, $hashSize) !== str_repeat("\0", $hashSize)) {
                throw new RuntimeException('Existing entitlement slot ' . $slot . ' has no embedded Blob');
            }
        }
    }

    private static function runtimeVersion(array $previous, array $options): ?int
    {
        $version = array_key_exists('runtime_version', $options)
            ? $options['runtime_version'] : ($previous['runtime_version'] ?? null);
        if ($version !== null && (!is_int($version) || $version < 0 || $version > 0xffffffff)) {
            throw new RuntimeException('runtime_version must be a uint32 or null');
        }
        return $version;
    }

    private static function directoryHeaderSize(array $previous, array $options): int
    {
        return self::runtimeVersion($previous, $options) === null ? 88 : 96;
    }

    private static function executableFlags(array $previous, array $options, bool $isMain): int
    {
        $flags = array_key_exists('exec_seg_flags', $options)
            ? $options['exec_seg_flags'] : ($previous['exec_seg_flags'] ?? 0);
        if (!is_int($flags) || $flags < 0 || ($flags & ~0x3f1) !== 0) {
            throw new RuntimeException('Unsupported exec_seg_flags value');
        }
        $changedEntitlements = array_key_exists('entitlements', $options) ||
            array_key_exists('der_entitlements', $options);
        if ($changedEntitlements && !array_key_exists('exec_seg_flags', $options) &&
            ($flags & ~1) !== 0) {
            throw new RuntimeException(
                'Changing entitlements requires explicit exec_seg_flags to avoid stale execution privileges'
            );
        }
        $hasXml = array_key_exists('entitlements', $options)
            ? is_string($options['entitlements'])
            : (!$changedEntitlements && isset($previous['entitlements']));
        $hasDer = array_key_exists('der_entitlements', $options)
            ? is_string($options['der_entitlements'])
            : (!$changedEntitlements && isset($previous['der_entitlements']));
        $hasEntitlements = $hasXml || $hasDer;
        if (($flags & ~1) !== 0 && !$hasEntitlements) {
            throw new RuntimeException('Execution privileges require corresponding entitlements');
        }
        return $isMain ? ($flags | 1) : ($flags & ~1);
    }

    private static function prepareSpecialSlots(array $options, array $previous = []): array
    {
        $slots = $options['special_slots'] ?? [];
        if (!is_array($slots)) {
            throw new RuntimeException('special_slots must be an array');
        }
        $hashes = [];
        foreach ($slots as $slot => $rawBytes) {
            $number = filter_var($slot, FILTER_VALIDATE_INT);
            if (!in_array($number, [1, 3, 4], true) || !is_string($rawBytes)) {
                throw new RuntimeException('special_slots accepts raw bytes for slots 1, 3 and 4');
            }
            $hashes[$number] = hash('sha256', $rawBytes, true);
        }
        $blobs = [];
        $raw = $options['requirements_blob'] ??
            self::be32(0xfade0c01) . self::be32(12) . self::be32(0);
        if (!is_string($raw) || strlen($raw) < 12 || self::u32($raw, 0, 'big') !== 0xfade0c01 ||
                self::u32($raw, 4, 'big') !== strlen($raw)) {
            throw new RuntimeException('requirements_blob must be a complete CSMAGIC_REQUIREMENTS blob');
        }
        $blobs[2] = $raw;
        $hashes[2] = hash('sha256', $raw, true);
        $replacedEntitlements = array_key_exists('entitlements', $options);
        $replacedDerEntitlements = array_key_exists('der_entitlements', $options);
        foreach ([5 => ['entitlements', 0xfade7171], 7 => ['der_entitlements', 0xfade7172]] as $slot => $spec) {
            $explicit = array_key_exists($spec[0], $options);
            // A changed XML/DER representation makes the unprovided counterpart stale.
            $replacedOther = $slot === 5 ? $replacedDerEntitlements : $replacedEntitlements;
            $content = $explicit ? $options[$spec[0]]
                : ($replacedOther ? null : ($previous[$spec[0]] ?? null));
            if ($content === null) {
                continue;
            }
            if (!is_string($content)) {
                throw new RuntimeException($spec[0] . ' must be raw bytes or null to remove');
            }
            $raw = self::be32($spec[1]) . self::be32(strlen($content) + 8) . $content;
            $blobs[$slot] = $raw;
            $hashes[$slot] = hash('sha256', $raw, true);
        }
        ksort($blobs);
        return [$hashes, $blobs];
    }

    private static function buildCodeDirectory($handle, string $identifier, int $codeLimit,
        int $pageCount, array $slotHashes, int $specialCount, int $execBase, int $execSize,
        bool $isMain, array $previous, array $options): string
    {
        $runtime = self::runtimeVersion($previous, $options);
        $hasRuntime = $runtime !== null;
        $identOffset = $hasRuntime ? 96 : self::CD_HEADER_SIZE;
        $hashOffset = $identOffset + strlen($identifier) + 1 + $specialCount * self::HASH_SIZE;
        $directorySize = $hashOffset + $pageCount * self::HASH_SIZE;
        $execFlags = self::executableFlags($previous, $options, $isMain);
        $directory = self::be32(0xfade0c02) . self::be32($directorySize) .
            self::be32($hasRuntime ? 0x20500 : 0x20400) .
            self::be32(0x2 | ($hasRuntime ? 0x10000 : 0)) . self::be32($hashOffset) .
            self::be32($identOffset) . self::be32($specialCount) . self::be32($pageCount) .
            self::be32($codeLimit) . pack('C4', 32, 2, 0, 12) .
            self::be32(0) . self::be32(0) . self::be32(0) . self::be32(0) .
            self::be64(0) . self::be64($execBase) . self::be64($execSize) .
            self::be64($execFlags) .
            ($hasRuntime ? self::be32($runtime) . self::be32(0) : '') .
            $identifier . "\0";
        for ($slot = $specialCount; $slot >= 1; $slot--) {
            $directory .= $slotHashes[$slot] ?? str_repeat("\0", self::HASH_SIZE);
        }
        if (fseek($handle, 0) !== 0) {
            throw new RuntimeException('Unable to seek Mach-O for page hashing');
        }
        for ($page = 0; $page < $pageCount; $page++) {
            $bytes = self::readExactly($handle, min(self::PAGE_SIZE, $codeLimit - $page * self::PAGE_SIZE));
            $directory .= hash('sha256', $bytes, true);
        }
        return $directory;
    }

    private static function buildSuperBlob(string $directory, array $extraBlobs): string
    {
        $count = 1 + count($extraBlobs);
        $offset = 12 + 8 * $count;
        $index = self::be32(0) . self::be32($offset);
        $payload = $directory;
        $offset += strlen($directory);
        foreach ($extraBlobs as $slot => $blob) {
            $index .= self::be32($slot) . self::be32($offset);
            $payload .= $blob;
            $offset += strlen($blob);
        }
        return self::be32(0xfade0cc0) . self::be32($offset) . self::be32($count) . $index . $payload;
    }

    private static function signFatFile($source, string $targetPath, array $fat, array $plan,
        string $identifier, array $options): void
    {
        if ($fat['overlay_size'] > 0) {
            throw new RuntimeException('FAT file contains an unsigned global overlay; move payload into signed slices before signing');
        }
        $scratch = [];
        try {
            foreach ($fat['architectures'] as $index => $slice) {
                $path = tempnam(dirname($targetPath), '.rcmaker-slice-');
                if ($path === false) {
                    throw new RuntimeException('Unable to create temporary architecture slice');
                }
                $scratch[] = ['path' => $path, 'slice' => $slice, 'plan' => $plan['architectures'][$index]];
                $dest = self::open($path, 'w+b');
                try {
                    self::copyRange($source, $dest, $slice['offset'], $slice['size']);
                } finally {
                    fclose($dest);
                }
                self::signThinFile($path, $identifier, $options);
                clearstatcache(true, $path);
                if (filesize($path) !== $plan['architectures'][$index]['size']) {
                    throw new RuntimeException('Architecture signature size differs from planned FAT layout');
                }
            }

            usort($scratch, static fn (array $a, array $b): int => $a['slice']['offset'] <=> $b['slice']['offset']);
            $dest = self::open($targetPath, 'w+b');
            try {
                self::copyRange($source, $dest, 0, $fat['fat_header_size']);
                $targetCursor = $fat['fat_header_size'];
                foreach ($scratch as $item) {
                    $slice = $item['slice'];
                    $planned = $item['plan'];
                    $targetOffset = $planned['offset'];
                    if ($targetOffset !== self::aligned($targetCursor, 1 << $planned['fat_align'])) {
                        throw new RuntimeException('Planned FAT architecture offset is inconsistent');
                    }
                    self::writeZeros($dest, $targetOffset - $targetCursor);
                    $signed = self::open($item['path'], 'rb');
                    try {
                        $newSize = self::fileLength($signed);
                        if ($newSize !== $planned['size']) {
                            throw new RuntimeException('FAT architecture grew after layout planning');
                        }
                        self::copyRange($signed, $dest, 0, $newSize);
                    } finally {
                        fclose($signed);
                    }
                    $record = $slice['fat_record_offset'];
                    $fieldOrder = $fat['fat_endian'];
                    if ($fat['fat64']) {
                        self::writeAt($dest, $record + 8, self::pack64($targetOffset, $fieldOrder) . self::pack64($newSize, $fieldOrder));
                    } else {
                        if ($targetOffset > 0xffffffff || $newSize > 0xffffffff) {
                            throw new RuntimeException('Signed FAT32 slice exceeds 32-bit FAT offset/size');
                        }
                        self::writeAt($dest, $record + 8, self::pack32($targetOffset, $fieldOrder) . self::pack32($newSize, $fieldOrder));
                    }
                    self::writeAt($dest, $record + ($fat['fat64'] ? 24 : 16),
                        self::pack32($planned['fat_align'], $fieldOrder));
                    if (fseek($dest, $targetOffset + $newSize) !== 0) {
                        throw new RuntimeException('Cannot advance FAT output cursor');
                    }
                    $targetCursor = $targetOffset + $newSize;
                }
                fflush($dest);
            } finally {
                fclose($dest);
            }
        } finally {
            foreach ($scratch as $item) {
                @unlink($item['path']);
            }
        }
    }

    private static function verifySlice($handle, array $slice, array $expectedSpecialSlots): array
    {
        $signature = $slice['code_signature'];
        if ($signature === null) {
            throw new RuntimeException('Unsigned Mach-O slice cpu=' . $slice['cpu']);
        }
        $off = $signature['dataoff'];
        $size = $signature['datasize'];
        if ($off < 0 || $size < 20 || $size > self::MAX_SIGNATURE_SIZE || $off + $size > $slice['size']) {
            throw new RuntimeException('Out-of-range Mach-O code signature');
        }
        $linkedit = self::findLinkedit($slice);
        if ($linkedit === null || $off < $linkedit['fileoff'] ||
            $off + $size > $linkedit['fileoff'] + $linkedit['filesize']) {
            throw new RuntimeException('Mach-O code signature is outside __LINKEDIT');
        }
        $raw = self::readAt($handle, $slice['offset'] + $off, $size);
        if (self::u32($raw, 0, 'big') !== 0xfade0cc0 || self::u32($raw, 4, 'big') !== $size) {
            throw new RuntimeException('Invalid embedded SuperBlob header or size');
        }
        $count = self::u32($raw, 8, 'big');
        if ($count < 1 || $count > 256 || 12 + 8 * $count > $size) {
            throw new RuntimeException('Invalid SuperBlob index count');
        }
        $blobs = [];
        $spans = [];
        for ($i = 0; $i < $count; $i++) {
            $entry = 12 + $i * 8;
            $slot = self::u32($raw, $entry, 'big');
            $position = self::u32($raw, $entry + 4, 'big');
            if ($position < 12 + 8 * $count || $position + 8 > $size || array_key_exists($slot, $blobs)) {
                throw new RuntimeException('Invalid or duplicated SuperBlob index');
            }
            $length = self::u32($raw, $position + 4, 'big');
            if ($length < 8 || $length > $size - $position) {
                throw new RuntimeException('Out-of-range embedded Blob');
            }
            foreach ($spans as $span) {
                if ($position < $span[1] && $position + $length > $span[0]) {
                    throw new RuntimeException('Overlapping SuperBlob entries');
                }
            }
            $spans[] = [$position, $position + $length];
            $blobs[$slot] = substr($raw, $position, $length);
        }
        if (!isset($blobs[0])) {
            throw new RuntimeException('SuperBlob has no CodeDirectory');
        }
        $cd = $blobs[0];
        $len = strlen($cd);
        $version = $len >= 12 ? self::u32($cd, 8, 'big') : 0;
        if ($len < self::CD_HEADER_SIZE || self::u32($cd, 0, 'big') !== 0xfade0c02 ||
            self::u32($cd, 4, 'big') !== $len ||
            !in_array($version, [0x20400, 0x20500], true) ||
            ($version === 0x20500 && $len < 96)) {
            throw new RuntimeException('Invalid or unsupported CodeDirectory');
        }
        if (ord($cd[36]) !== 32 || ord($cd[37]) !== 2 ||
            ord($cd[38]) !== 0 || ord($cd[39]) !== 12 ||
            (self::u32($cd, 12, 'big') & 2) === 0 ||
            self::u32($cd, 40, 'big') !== 0 ||
            self::u32($cd, 44, 'big') !== 0 ||
            self::u32($cd, 48, 'big') !== 0 ||
            self::u32($cd, 52, 'big') !== 0 ||
            self::u64($cd, 56, 'big') !== 0 ||
            ($version === 0x20500 && self::u32($cd, 92, 'big') !== 0)) {
            throw new RuntimeException('Unsupported CodeDirectory hash type or page size');
        }
        $hashOffset = self::u32($cd, 16, 'big');
        $identOffset = self::u32($cd, 20, 'big');
        $nSpecial = self::u32($cd, 24, 'big');
        $nCode = self::u32($cd, 28, 'big');
        $limit = self::u32($cd, 32, 'big');
        if ($limit !== $off || $nSpecial > 64 || $nCode !== intdiv($limit + 4095, 4096) ||
            $hashOffset < $nSpecial * 32 || $hashOffset > $len ||
            $nCode > intdiv($len - $hashOffset, 32) ||
            $hashOffset + $nCode * 32 !== $len ||
            $identOffset < ($version === 0x20500 ? 96 : self::CD_HEADER_SIZE) ||
            $identOffset >= $hashOffset - $nSpecial * 32) {
            throw new RuntimeException('Malformed CodeDirectory slot offsets or codeLimit');
        }
        $idEnd = strpos($cd, "\0", $identOffset);
        if ($idEnd === false || $idEnd >= $hashOffset - $nSpecial * 32) {
            throw new RuntimeException('Invalid CodeDirectory identifier');
        }
        $identifier = substr($cd, $identOffset, $idEnd - $identOffset);
        $validatedSlots = [];
        foreach ($blobs as $slot => $blob) {
            if ($slot === 0 || !in_array($slot, [2, 5, 7], true)) {
                if ($slot !== 0) {
                    throw new RuntimeException('Unsupported embedded signature slot ' . $slot);
                }
                continue;
            }
            if ($slot > $nSpecial ||
                !hash_equals(substr($cd, $hashOffset - $slot * 32, 32), hash('sha256', $blob, true))) {
                throw new RuntimeException('Embedded special slot hash mismatch ' . $slot);
            }
            $expectedMagic = [2 => 0xfade0c01, 5 => 0xfade7171, 7 => 0xfade7172][$slot];
            if (self::u32($blob, 0, 'big') !== $expectedMagic) {
                throw new RuntimeException('Invalid embedded special slot magic ' . $slot);
            }
            $validatedSlots[$slot] = true;
        }
        $externalVerified = [];
        foreach ($expectedSpecialSlots as $slot => $bytes) {
            $slot = filter_var($slot, FILTER_VALIDATE_INT);
            if (!in_array($slot, [1, 3, 4], true) || !is_string($bytes) || $slot > $nSpecial) {
                throw new RuntimeException('Unsupported or missing expected external special slot');
            }
            if (!hash_equals(substr($cd, $hashOffset - $slot * 32, 32), hash('sha256', $bytes, true))) {
                throw new RuntimeException('External special slot hash mismatch ' . $slot);
            }
            $externalVerified[] = $slot;
            $validatedSlots[$slot] = true;
        }
        $unverifiedSlots = [];
        for ($slot = 1; $slot <= $nSpecial; $slot++) {
            $stored = substr($cd, $hashOffset - $slot * 32, 32);
            if ($stored === str_repeat("\0", 32) || isset($validatedSlots[$slot])) {
                continue;
            }
            if (!in_array($slot, [1, 3, 4], true)) {
                throw new RuntimeException('Unmatched embedded CodeDirectory special slot ' . $slot);
            }
            $unverifiedSlots[] = $slot;
        }
        if (fseek($handle, $slice['offset']) !== 0) {
            throw new RuntimeException('Cannot seek to signed architecture');
        }
        for ($page = 0; $page < $nCode; $page++) {
            $content = self::readExactly($handle, min(4096, $limit - $page * 4096));
            if (!hash_equals(substr($cd, $hashOffset + $page * 32, 32), hash('sha256', $content, true))) {
                throw new RuntimeException('Mach-O code page hash mismatch at page ' . $page . ', cpu=' . $slice['cpu']);
            }
        }
        if ($off + $size !== $slice['size']) {
            throw new RuntimeException('Mach-O slice contains trailing bytes not covered by signature');
        }
        return [
            'cpu' => $slice['cpu'],
            'subtype' => $slice['subtype'],
            'cdhash' => substr(hash('sha256', $cd), 0, 40),
            'identifier' => $identifier,
            'code_limit' => $limit,
            'signature_offset' => $off,
            'signature_size' => $size,
            'verified_external_special_slots' => $externalVerified,
            'unverified_external_special_slots' => $unverifiedSlots,
        ];
    }

    private static function parse($handle): array
    {
        $length = self::fileLength($handle);
        if ($length < 4) {
            throw new RuntimeException('Mach-O file is too short');
        }
        $magic = bin2hex(self::readAt($handle, 0, 4));
        $fatKinds = [
            'cafebabe' => ['big', false], 'bebafeca' => ['little', false],
            'cafebabf' => ['big', true], 'bfbafeca' => ['little', true],
        ];
        if (!isset($fatKinds[$magic])) {
            $thin = self::parseThin($handle, 0, $length);
            return ['type' => 'thin', 'size' => $length, 'architectures' => [$thin]];
        }
        [$order, $is64] = $fatKinds[$magic];
        if ($length < 8) {
            throw new RuntimeException('Truncated FAT header');
        }
        $count = self::u32(self::readAt($handle, 4, 4), 0, $order);
        $entrySize = $is64 ? 32 : 20;
        $headerLength = 8 + $count * $entrySize;
        if ($count < 1 || $count > 2048 || $headerLength > $length) {
            throw new RuntimeException('Invalid FAT architecture count or header');
        }
        $table = self::readAt($handle, 8, $headerLength - 8);
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $base = $i * $entrySize;
            $cpu = self::u32($table, $base, $order);
            $subtype = self::u32($table, $base + 4, $order);
            $off = $is64 ? self::u64($table, $base + 8, $order) : self::u32($table, $base + 8, $order);
            $size = $is64 ? self::u64($table, $base + 16, $order) : self::u32($table, $base + 12, $order);
            $align = self::u32($table, $base + ($is64 ? 24 : 16), $order);
            if ($align > 30 || $off < $headerLength || $size < 28 ||
                $off % (1 << $align) !== 0 || $off > $length || $size > $length - $off) {
                throw new RuntimeException('Invalid FAT slice offset, size or alignment');
            }
            $entries[] = [
                'cpu' => $cpu, 'subtype' => $subtype, 'offset' => $off, 'size' => $size,
                'fat_align' => $align, 'fat_record_offset' => 8 + $base,
            ];
        }
        $sorted = $entries;
        usort($sorted, static fn ($a, $b) => $a['offset'] <=> $b['offset']);
        $previousEnd = $headerLength;
        foreach ($sorted as $entry) {
            if ($entry['offset'] < $previousEnd) {
                throw new RuntimeException('Overlapping FAT slices');
            }
            $previousEnd = $entry['offset'] + $entry['size'];
        }
        $slices = [];
        foreach ($entries as $entry) {
            $slice = self::parseThin($handle, $entry['offset'], $entry['size']);
            if ($slice['cpu'] !== $entry['cpu'] || $slice['subtype'] !== $entry['subtype']) {
                throw new RuntimeException('FAT architecture header differs from Mach-O slice');
            }
            $slices[] = array_merge($slice, [
                'fat_align' => $entry['fat_align'],
                'fat_record_offset' => $entry['fat_record_offset'],
            ]);
        }
        return [
            'type' => 'fat', 'size' => $length, 'fat64' => $is64, 'fat_endian' => $order,
            'fat_header_size' => $headerLength, 'architectures' => $slices,
            'overlay_size' => $length - $previousEnd,
        ];
    }

    private static function parseThin($handle, int $offset, int $size): array
    {
        if ($size < 28) {
            throw new RuntimeException('Truncated Mach-O header');
        }
        $header = self::readAt($handle, $offset, min(32, $size));
        $magic = bin2hex(substr($header, 0, 4));
        $kinds = [
            'cefaedfe' => ['little', false], 'feedface' => ['big', false],
            'cffaedfe' => ['little', true], 'feedfacf' => ['big', true],
        ];
        if (!isset($kinds[$magic])) {
            throw new RuntimeException('Unsupported Mach-O magic ' . $magic);
        }
        [$endian, $is64] = $kinds[$magic];
        $headerSize = $is64 ? 32 : 28;
        if ($size < $headerSize) {
            throw new RuntimeException('Truncated 64-bit Mach-O header');
        }
        $cpu = self::u32($header, 4, $endian);
        $subtype = self::u32($header, 8, $endian);
        $filetype = self::u32($header, 12, $endian);
        $count = self::u32($header, 16, $endian);
        $commandsSize = self::u32($header, 20, $endian);
        if ($count > 65535 || $commandsSize > 16777216 || $commandsSize > $size - $headerSize ||
            $commandsSize < 8 * $count) {
            throw new RuntimeException('Invalid Mach-O load command count or size');
        }
        $segments = [];
        $commands = [];
        $codeSignature = null;
        $cursor = $headerSize;
        for ($i = 0; $i < $count; $i++) {
            if ($cursor > $headerSize + $commandsSize - 8) {
                throw new RuntimeException('Truncated Mach-O load commands');
            }
            $prefix = self::readAt($handle, $offset + $cursor, 8);
            $cmd = self::u32($prefix, 0, $endian);
            $cmdSize = self::u32($prefix, 4, $endian);
            if ($cmdSize < 8 || $cmdSize % ($is64 ? 8 : 4) !== 0 ||
                $cmdSize > $headerSize + $commandsSize - $cursor) {
                throw new RuntimeException('Malformed Mach-O load command size');
            }
            $commands[] = ['cmd' => $cmd, 'cmdsize' => $cmdSize, 'command_offset' => $cursor];
            if ($cmd === self::LC_SEGMENT || $cmd === self::LC_SEGMENT_64) {
                if ($is64 !== ($cmd === self::LC_SEGMENT_64)) {
                    throw new RuntimeException('Mach-O segment command bitness mismatch');
                }
                $raw = self::readAt($handle, $offset + $cursor, $cmdSize);
                $segmentHeader = $is64 ? 72 : 56;
                $sectionSize = $is64 ? 80 : 68;
                if ($cmdSize < $segmentHeader) {
                    throw new RuntimeException('Mach-O segment command is truncated');
                }
                $sectionCount = self::u32($raw, $is64 ? 64 : 48, $endian);
                if ($cmdSize < $segmentHeader || $sectionCount > intdiv($cmdSize - $segmentHeader, $sectionSize)) {
                    throw new RuntimeException('Malformed Mach-O section table');
                }
                $fileoff = $is64 ? self::u64($raw, 40, $endian) : self::u32($raw, 32, $endian);
                $filesize = $is64 ? self::u64($raw, 48, $endian) : self::u32($raw, 36, $endian);
                if ($filesize > 0 && ($fileoff > $size || $filesize > $size - $fileoff)) {
                    throw new RuntimeException('Mach-O segment exceeds slice file bounds');
                }
                $sectionList = [];
                for ($j = 0; $j < $sectionCount; $j++) {
                    $start = $segmentHeader + $j * $sectionSize;
                    $sectionList[] = [
                        'name' => rtrim(substr($raw, $start, 16), "\0"),
                        'segment' => rtrim(substr($raw, $start + 16, 16), "\0"),
                        'addr' => self::u64or32($raw, $start + 32, $endian, $is64),
                        'size' => self::u64or32($raw, $start + ($is64 ? 40 : 36), $endian, $is64),
                        'offset' => self::u32($raw, $start + ($is64 ? 48 : 40), $endian),
                        'align' => self::u32($raw, $start + ($is64 ? 52 : 44), $endian),
                        'flags' => self::u32($raw, $start + ($is64 ? 64 : 56), $endian),
                        'command_offset' => $cursor + $start,
                    ];
                }
                $segments[] = [
                    'name' => rtrim(substr($raw, 8, 16), "\0"),
                    'vmaddr' => self::u64or32($raw, 24, $endian, $is64),
                    'vmsize' => self::u64or32($raw, $is64 ? 32 : 28, $endian, $is64),
                    'fileoff' => $fileoff, 'filesize' => $filesize,
                    'maxprot' => self::u32($raw, $is64 ? 56 : 40, $endian),
                    'initprot' => self::u32($raw, $is64 ? 60 : 44, $endian),
                    'nsects' => $sectionCount, 'sections' => $sectionList,
                    'command_offset' => $cursor,
                ];
            } elseif ($cmd === self::LC_CODE_SIGNATURE) {
                if ($cmdSize !== 16 || $codeSignature !== null) {
                    throw new RuntimeException('Invalid or duplicate LC_CODE_SIGNATURE');
                }
                $raw = self::readAt($handle, $offset + $cursor, 16);
                $dataoff = self::u32($raw, 8, $endian);
                $datasize = self::u32($raw, 12, $endian);
                if ($datasize > 0 && ($dataoff > $size || $datasize > $size - $dataoff)) {
                    throw new RuntimeException('Out-of-bounds LC_CODE_SIGNATURE');
                }
                $codeSignature = ['command_offset' => $cursor, 'dataoff' => $dataoff, 'datasize' => $datasize];
            }
            $cursor += $cmdSize;
        }
        if ($cursor !== $headerSize + $commandsSize) {
            throw new RuntimeException('Mach-O sizeofcmds differs from actual command lengths');
        }
        return [
            'offset' => $offset, 'size' => $size, 'cpu' => $cpu, 'subtype' => $subtype,
            'filetype' => $filetype, 'is64' => $is64, 'endian' => $endian,
            'header_size' => $headerSize, 'ncmds' => $count, 'sizeofcmds' => $commandsSize,
            'commands' => $commands, 'segments' => $segments, 'code_signature' => $codeSignature,
        ];
    }

    private static function findLinkedit(array $slice): ?array
    {
        foreach ($slice['segments'] as $segment) {
            if ($segment['name'] === '__LINKEDIT') {
                return $segment;
            }
        }
        return null;
    }

    private static function findExecutableSegment(array $slice): ?array
    {
        foreach ($slice['segments'] as $segment) {
            if ($segment['name'] === '__TEXT' && ($segment['initprot'] & 4) !== 0) {
                return $segment;
            }
        }
        foreach ($slice['segments'] as $segment) {
            if (($segment['initprot'] & 4) !== 0 && $segment['filesize'] > 0) {
                return $segment;
            }
        }
        return null;
    }

    private static function checkVmGrowth(array $slice, array $linkedit, int $newVmSize): void
    {
        if ($newVmSize <= $linkedit['vmsize']) {
            return;
        }
        $end = $linkedit['vmaddr'] + $newVmSize;
        if ($end < $linkedit['vmaddr'] || (!$slice['is64'] && $end > 0x100000000)) {
            throw new RuntimeException('Growing __LINKEDIT exceeds the architecture VM address range');
        }
        foreach ($slice['segments'] as $segment) {
            if ($segment['command_offset'] === $linkedit['command_offset'] || $segment['vmsize'] === 0) {
                continue;
            }
            if ($linkedit['vmaddr'] < $segment['vmaddr'] + $segment['vmsize'] && $end > $segment['vmaddr']) {
                throw new RuntimeException('Growing __LINKEDIT would overlap another VM segment');
            }
        }
    }

    private static function fileLength($handle): int
    {
        $stat = fstat($handle);
        if ($stat === false || !isset($stat['size']) || $stat['size'] < 0) {
            throw new RuntimeException('Cannot determine Mach-O file size');
        }
        return (int) $stat['size'];
    }

    private static function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException('Cannot open Mach-O file: ' . $path);
        }
        return $handle;
    }

    private static function readAt($handle, int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0 || fseek($handle, $offset) !== 0) {
            throw new RuntimeException('Invalid Mach-O file read offset');
        }
        return self::readExactly($handle, $length);
    }

    private static function readExactly($handle, int $length): string
    {
        $content = '';
        while (strlen($content) < $length) {
            $chunk = fread($handle, $length - strlen($content));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Unexpected EOF while reading Mach-O');
            }
            $content .= $chunk;
        }
        return $content;
    }

    private static function writeAt($handle, int $offset, string $bytes): void
    {
        if ($offset < 0 || fseek($handle, $offset) !== 0) {
            throw new RuntimeException('Invalid Mach-O file write offset');
        }
        self::writeAll($handle, $bytes);
    }

    private static function writeAll($handle, string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;
        while ($written < $length) {
            $n = fwrite($handle, substr($bytes, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Unable to write Mach-O bytes');
            }
            $written += $n;
        }
    }

    private static function copyRange($src, $dst, int $start, int $length): void
    {
        if ($length < 0 || fseek($src, $start) !== 0) {
            throw new RuntimeException('Invalid range while copying Mach-O');
        }
        while ($length > 0) {
            $block = self::readExactly($src, min(1048576, $length));
            self::writeAll($dst, $block);
            $length -= strlen($block);
        }
    }

    private static function writeZeros($handle, int $amount): void
    {
        while ($amount > 0) {
            $block = str_repeat("\0", min(65536, $amount));
            self::writeAll($handle, $block);
            $amount -= strlen($block);
        }
    }

    private static function aligned(int $value, int $boundary): int
    {
        return intdiv($value + $boundary - 1, $boundary) * $boundary;
    }

    private static function u32(string $bytes, int $offset, string $order): int
    {
        return unpack($order === 'big' ? 'N' : 'V', substr($bytes, $offset, 4))[1];
    }

    private static function u64(string $bytes, int $offset, string $order): int
    {
        $first = self::u32($bytes, $offset, $order);
        $second = self::u32($bytes, $offset + 4, $order);
        $high = $order === 'big' ? $first : $second;
        $low = $order === 'big' ? $second : $first;
        if ($high > 0x7fffffff) {
            throw new RuntimeException('Mach-O unsigned 64-bit value exceeds PHP integer range');
        }
        return ($high << 32) | $low;
    }

    private static function u64or32(string $bytes, int $offset, string $order, bool $is64): int
    {
        return $is64 ? self::u64($bytes, $offset, $order) : self::u32($bytes, $offset, $order);
    }

    private static function pack32(int $value, string $order): string
    {
        return pack($order === 'big' ? 'N' : 'V', $value);
    }

    private static function pack64(int $value, string $order): string
    {
        $high = ($value >> 32) & 0xffffffff;
        $low = $value & 0xffffffff;
        return $order === 'big' ? pack('N2', $high, $low) : pack('V2', $low, $high);
    }

    private static function be32(int $value): string
    {
        return pack('N', $value);
    }

    private static function be64(int $value): string
    {
        return self::pack64($value, 'big');
    }
}

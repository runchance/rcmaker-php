<?php

declare(strict_types=1);

namespace RC\Cli;

use RuntimeException;

/**
 * Pure-PHP macOS Micro assembly and payload-aware ad-hoc signing.
 *
 * The upstream micro SAPI reads FAT32 i386 metadata at slice + 0x1000:
 * two big-endian absolute file offsets (payload start and exclusive limit).
 * Keeping the payload inside the final real slice lets MachOCodeSign hash it
 * while the limit hides the trailing Mach-O signature from the PHAR reader.
 */
final class MacosMicro
{
    private const I386 = 7;
    private const X86_64 = 0x01000007;
    private const ARM64 = 0x0100000c;
    // ARM64 Mach-O slices need 16 KiB page alignment. Keep all members at
    // that alignment so FAT repacking retains it across repeated signatures.
    private const FAT_ALIGN_EXPONENT = 14;
    private const ALIGN = 1 << self::FAT_ALIGN_EXPONENT;
    private const META = 4096;
    private const MARK_OFFSET = 256;
    private const MARK = 'RCMAKER_MICRO_FAT32_V1';
    private const INI_MAGIC = "\xfd\xf6\x69\xe6";

    /** @param string|array<string,string> $sfx */
    public static function combine(
        string|array $sfx,
        string $payload,
        string $target,
        string $ini = '',
        array $signOptions = []
    ): array {
        self::requireFile($payload);
        $targetStat = self::inspectTarget($target);
        if (strlen($ini) > 0xffffffff) {
            throw new RuntimeException('Micro INI exceeds the 32-bit header length');
        }
        $sources = self::sourceSlices($sfx);
        $copies = [];
        $stage = self::temporary(dirname($target));
        $options = $signOptions + ['identifier' => basename($target)];

        try {
            $real = [];
            foreach ($sources as $arch => $source) {
                $copy = self::temporary(dirname($target));
                $copies[] = $copy;
                self::copyFileRange($source['path'], $copy, $source['offset'], $source['size']);
                $signed = MachOCodeSign::sign($copy, $options);
                if (($signed['verified'] ?? false) !== true) {
                    throw new RuntimeException('Cannot verify signed Micro SFX ' . $arch);
                }
                $info = MachOCodeSign::inspect($copy)['architectures'][0];
                $real[] = [
                    'cpu' => $info['cpu'], 'subtype' => $info['subtype'],
                    'path' => $copy, 'size' => self::fileSize($copy),
                ];
            }

            $iniBytes = $ini === '' ? '' : self::INI_MAGIC . pack('N', strlen($ini)) . $ini;
            $payloadSize = self::fileSize($payload);
            if ($payloadSize === 0) {
                throw new RuntimeException('Micro PHAR payload cannot be empty');
            }
            $slices = array_merge([[
                'cpu' => self::I386, 'subtype' => 3,
                'path' => null, 'size' => self::META + 16,
            ]], $real);
            $finalIndex = count($slices) - 1;
            $cursor = self::roundUp(8 + count($slices) * 20);
            foreach ($slices as $index => &$slice) {
                $cursor = self::roundUp($cursor);
                $slice['offset'] = $cursor;
                if ($index === $finalIndex) {
                    $slice['size'] += strlen($iniBytes) + $payloadSize;
                }
                self::checkFat32($slice['offset'], $slice['size']);
                $cursor += $slice['size'];
            }
            unset($slice);
            $start = $slices[$finalIndex]['offset'] + $real[count($real) - 1]['size'];
            $limit = $start + strlen($iniBytes) + $payloadSize;

            $output = self::open($stage, 'w+b');
            try {
                self::writeAll($output, pack('N2', 0xcafebabe, count($slices)));
                foreach ($slices as $slice) {
                    self::writeAll($output, pack('N5',
                        $slice['cpu'], $slice['subtype'], $slice['offset'], $slice['size'],
                        self::FAT_ALIGN_EXPONENT));
                }
                foreach ($slices as $index => $slice) {
                    self::padTo($output, $slice['offset']);
                    if ($index === 0) {
                        self::writeAll($output, self::metadataStub($start, $limit));
                        continue;
                    }
                    $source = self::open($slice['path'], 'rb');
                    try {
                        self::copyBytes($source, $output, self::fileSize($slice['path']));
                    } finally {
                        fclose($source);
                    }
                    if ($index === $finalIndex) {
                        self::writeAll($output, $iniBytes);
                        $source = self::open($payload, 'rb');
                        try {
                            self::copyBytes($source, $output, $payloadSize);
                        } finally {
                            fclose($source);
                        }
                    }
                }
                if (!fflush($output) || self::streamSize($output) !== $cursor) {
                    throw new RuntimeException('FAT32 assembly length mismatch');
                }
            } finally {
                fclose($output);
            }

            $signed = self::resign($stage, $options);
            @chmod($stage, 0755);
            self::publish($stage, $target, $targetStat);
            return $signed;
        } finally {
            foreach ($copies as $copy) {
                @unlink($copy);
            }
            if (is_file($stage)) {
                @unlink($stage);
            }
        }
    }

    /**
     * Safe as a MacAppSigner callback. Unmarked Mach-O files use core signing.
     *
     * @return array<string,mixed>
     */
    public static function resign(string $path, array $signOptions = []): array
    {
        $layout = MachOCodeSign::inspect($path);
        $micro = self::readMetadata($path, $layout);
        if ($micro === null) {
            return MachOCodeSign::sign($path, $signOptions);
        }

        $last = self::lastReal($layout);
        $start = $micro['start'];
        $limit = $micro['limit'];
        if ($start <= $last['offset'] || $start >= $limit ||
            $limit > $last['offset'] + $last['size']) {
            throw new RuntimeException('Micro metadata points outside the final FAT slice');
        }
        $oldSignature = $last['code_signature'];
        if ($oldSignature !== null &&
            $oldSignature['dataoff'] + $oldSignature['datasize'] === $last['size'] &&
            $limit > $last['offset'] + $oldSignature['dataoff']) {
            throw new RuntimeException('Micro payload overlaps a terminal signature');
        }
        self::checkIni($path, $start, $limit);
        $payloadHash = self::hashRange($path, $start, $limit - $start);

        // Preserve the identifier when resign() is invoked without options.
        // This also prevents a private temporary basename from leaking into the
        // resulting CodeDirectory identifier.
        $options = $signOptions;
        if (!isset($options['identifier'])) {
            try {
                $verified = MachOCodeSign::verify($path);
                $options['identifier'] = $verified['architectures'][0]['identifier'];
            } catch (RuntimeException) {
                $options['identifier'] = basename($path);
            }
        }
        $stage = self::temporary(dirname($path));
        try {
            self::copyFileRange($path, $stage, 0, self::fileSize($path));
            $plan = MachOCodeSign::planLayout($stage, $options);
            $newI386 = null;
            $newLast = null;
            foreach ($plan['architectures'] as $slice) {
                if ($slice['cpu'] === self::I386) {
                    $newI386 = $slice;
                }
                if ($slice['old_offset'] === $last['offset'] && $slice['cpu'] === $last['cpu']) {
                    $newLast = $slice;
                }
            }
            if ($newI386 === null || $newLast === null) {
                throw new RuntimeException('Micro FAT slice layout unexpectedly changed');
            }
            $newStart = $newLast['offset'] + $start - $last['offset'];
            $newLimit = $newStart + $limit - $start;
            if ($newLimit > $newLast['offset'] + $newLast['code_limit']) {
                throw new RuntimeException('Micro payload would overlap the new code signature');
            }
            $stream = self::open($stage, 'c+b');
            try {
                self::writeAt($stream, $newI386['old_offset'] + self::META,
                    self::metaBytes($newStart, $newLimit));
                if (!fflush($stream)) {
                    throw new RuntimeException('Cannot flush updated Micro metadata');
                }
            } finally {
                fclose($stream);
            }
            $result = MachOCodeSign::sign($stage, $options);
            $signed = MachOCodeSign::inspect($stage);
            $meta = self::readMetadata($stage, $signed);
            $final = self::lastReal($signed);
            $signature = $final['code_signature'];
            if (($result['verified'] ?? false) !== true || $meta === null ||
                $meta['start'] !== $newStart || $meta['limit'] !== $newLimit ||
                self::hashRange($stage, $newStart, $newLimit - $newStart) !== $payloadHash ||
                $signature === null ||
                $signature['dataoff'] + $signature['datasize'] !== $final['size'] ||
                $newLimit > $final['offset'] + $signature['dataoff']) {
                throw new RuntimeException('Micro payload/metadata/signature validation failed');
            }
            self::checkIni($stage, $newStart, $newLimit);
            $mode = fileperms($path);
            if ($mode !== false) {
                @chmod($stage, $mode & 0777);
            }
            if (!@rename($stage, $path)) {
                throw new RuntimeException('Cannot atomically replace the signed Micro executable');
            }
            return $result + [
                'payload_start' => $newStart,
                'payload_limit' => $newLimit,
                'payload_size' => $newLimit - $newStart,
            ];
        } finally {
            if (is_file($stage)) {
                @unlink($stage);
            }
        }
    }

    /** @return array<string,array{path:string,offset:int,size:int}> */
    private static function sourceSlices(string|array $sfx): array
    {
        if (is_array($sfx)) {
            if (count($sfx) !== 2 || !isset($sfx['x86_64'], $sfx['aarch64'])) {
                throw new RuntimeException('Universal Micro requires x86_64 and aarch64 thin SFX paths');
            }
            $selected = [];
            foreach (['x86_64' => self::X86_64, 'aarch64' => self::ARM64] as $arch => $cpu) {
                $path = $sfx[$arch];
                if (!is_string($path)) {
                    throw new RuntimeException('Universal SFX paths must be strings');
                }
                self::requireFile($path);
                $layout = MachOCodeSign::inspect($path);
                $slice = $layout['architectures'][0];
                if ($layout['type'] !== 'thin' || $slice['cpu'] !== $cpu ||
                    $slice['filetype'] !== 2) {
                    throw new RuntimeException($arch . ' SFX must be a thin Mach-O executable');
                }
                $selected[$arch] = ['path' => $path, 'offset' => 0, 'size' => $slice['size']];
            }
            return $selected;
        }

        self::requireFile($sfx);
        $layout = MachOCodeSign::inspect($sfx);
        if ($layout['type'] === 'fat' && ($layout['fat64'] || $layout['overlay_size'] !== 0)) {
            throw new RuntimeException('Micro SFX must use FAT32 without an external overlay');
        }
        $selected = [];
        foreach ($layout['architectures'] as $slice) {
            $arch = match ($slice['cpu']) {
                self::X86_64 => 'x86_64',
                self::ARM64 => 'aarch64',
                self::I386 => null,
                default => throw new RuntimeException('Unsupported macOS SFX CPU ' . $slice['cpu']),
            };
            if ($arch === null) {
                continue;
            }
            if (isset($selected[$arch]) || $slice['filetype'] !== 2) {
                throw new RuntimeException('MacOS SFX requires one MH_EXECUTE slice per architecture');
            }
            $selected[$arch] = ['path' => $sfx,
                'offset' => $slice['offset'], 'size' => $slice['size']];
        }
        if ($selected === []) {
            throw new RuntimeException('No supported 64-bit Micro executable in SFX');
        }
        $ordered = [];
        foreach (['x86_64', 'aarch64'] as $arch) {
            if (isset($selected[$arch])) {
                $ordered[$arch] = $selected[$arch];
            }
        }
        return $ordered;
    }

    private static function metadataStub(int $start, int $limit): string
    {
        // Minimal MH_EXECUTE i386, a genuine 32-bit Mach-O with a 4 KiB
        // __TEXT segment. Core adds __LINKEDIT and LC_CODE_SIGNATURE.
        $header = pack('V7', 0xfeedface, self::I386, 3, 2, 1, 56, 0);
        $text = pack('V2', 1, 56) . str_pad('__TEXT', 16, "\0") .
            pack('V8', 0x1000, 4096, 0, 4096, 5, 5, 0, 0);
        $bytes = str_pad($header . $text, self::MARK_OFFSET, "\0") . self::MARK;
        return str_pad($bytes, self::META, "\0") . self::metaBytes($start, $limit);
    }

    private static function metaBytes(int $start, int $limit): string
    {
        if ($start < 0 || $limit <= $start) {
            throw new RuntimeException('Invalid Micro payload boundaries');
        }
        return pack('N4', ($start >> 32) & 0xffffffff, $start & 0xffffffff,
            ($limit >> 32) & 0xffffffff, $limit & 0xffffffff);
    }

    /** @return array{start:int,limit:int}|null */
    private static function readMetadata(string $path, array $layout): ?array
    {
        if ($layout['type'] !== 'fat' || $layout['fat64']) {
            return null;
        }
        $i386 = null;
        foreach ($layout['architectures'] as $slice) {
            if ($slice['cpu'] === self::I386) {
                if ($i386 !== null) {
                    throw new RuntimeException('Duplicate i386 metadata slices in FAT32');
                }
                $i386 = $slice;
            }
        }
        if ($i386 === null || $i386['size'] < self::META + 16) {
            return null;
        }
        $stream = self::open($path, 'rb');
        try {
            if (self::readAt($stream, $i386['offset'] + self::MARK_OFFSET,
                    strlen(self::MARK)) !== self::MARK) {
                return null;
            }
            $values = unpack('N4', self::readAt($stream,
                $i386['offset'] + self::META, 16));
        } finally {
            fclose($stream);
        }
        return [
            'start' => ($values[1] << 32) | $values[2],
            'limit' => ($values[3] << 32) | $values[4],
        ];
    }

    private static function lastReal(array $layout): array
    {
        $last = null;
        foreach ($layout['architectures'] as $slice) {
            if (!in_array($slice['cpu'], [self::X86_64, self::ARM64], true)) {
                continue;
            }
            if ($last === null || $slice['offset'] > $last['offset']) {
                $last = $slice;
            }
        }
        if ($last === null) {
            throw new RuntimeException('Micro FAT32 has no 64-bit executable slice');
        }
        return $last;
    }

    private static function checkIni(string $path, int $start, int $limit): void
    {
        if ($limit - $start <= 8) {
            return;
        }
        $stream = self::open($path, 'rb');
        try {
            $header = self::readAt($stream, $start, 8);
        } finally {
            fclose($stream);
        }
        if (substr($header, 0, 4) === self::INI_MAGIC) {
            $size = unpack('N', substr($header, 4, 4))[1];
            if (8 + $size >= $limit - $start) {
                throw new RuntimeException('Micro INI header exceeds PHAR limit');
            }
        }
    }

    private static function hashRange(string $path, int $offset, int $size): string
    {
        $stream = self::open($path, 'rb');
        try {
            if (fseek($stream, $offset) !== 0) {
                throw new RuntimeException('Cannot seek to Micro payload');
            }
            $ctx = hash_init('sha256');
            while ($size > 0) {
                $bytes = fread($stream, min($size, 1048576));
                if ($bytes === false || $bytes === '') {
                    throw new RuntimeException('Micro payload truncated while hashing');
                }
                hash_update($ctx, $bytes);
                $size -= strlen($bytes);
            }
            return hash_final($ctx);
        } finally {
            fclose($stream);
        }
    }

    private static function copyFileRange(string $source, string $target, int $offset, int $size): void
    {
        $input = self::open($source, 'rb');
        try {
            $output = self::open($target, 'w+b');
            try {
                if (fseek($input, $offset) !== 0) {
                    throw new RuntimeException('Cannot seek to SFX architecture slice');
                }
                self::copyBytes($input, $output, $size);
                if (!fflush($output)) {
                    throw new RuntimeException('Cannot flush SFX slice');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private static function copyBytes($source, $target, int $size): void
    {
        while ($size > 0) {
            $bytes = fread($source, min(1048576, $size));
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('Unexpected end of Micro input stream');
            }
            self::writeAll($target, $bytes);
            $size -= strlen($bytes);
        }
    }

    private static function writeAt($stream, int $offset, string $bytes): void
    {
        if (fseek($stream, $offset) !== 0) {
            throw new RuntimeException('Cannot seek to Micro metadata');
        }
        self::writeAll($stream, $bytes);
    }

    private static function readAt($stream, int $offset, int $size): string
    {
        if (fseek($stream, $offset) !== 0) {
            throw new RuntimeException('Cannot seek to Micro metadata');
        }
        $bytes = fread($stream, $size);
        if ($bytes === false || strlen($bytes) !== $size) {
            throw new RuntimeException('Cannot read complete Micro metadata');
        }
        return $bytes;
    }

    private static function padTo($stream, int $offset): void
    {
        $position = ftell($stream);
        if ($position === false || $position > $offset) {
            throw new RuntimeException('Overlapping FAT32 architecture slices');
        }
        while ($position < $offset) {
            $amount = min($offset - $position, 1048576);
            self::writeAll($stream, str_repeat("\0", $amount));
            $position += $amount;
        }
    }

    private static function writeAll($stream, string $bytes): void
    {
        $size = strlen($bytes);
        for ($offset = 0; $offset < $size;) {
            $written = fwrite($stream, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write Micro data');
            }
            $offset += $written;
        }
    }

    private static function checkFat32(int $offset, int $size): void
    {
        if ($offset < 0 || $size <= 0 || $offset > 0xffffffff ||
            $size > 0xffffffff || $offset + $size > 0xffffffff) {
            throw new RuntimeException('Micro FAT32 file exceeds 4 GiB capacity');
        }
    }

    private static function roundUp(int $size): int
    {
        return intdiv($size + self::ALIGN - 1, self::ALIGN) * self::ALIGN;
    }

    private static function requireFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Missing or unreadable Micro input ' . $path);
        }
    }

    /**
     * A missing private destination is published without replacing anything.
     * An existing destination must be an empty regular file. lstat also
     * catches dangling symlinks that file_exists would report as missing.
     *
     * @return array<string,int>|null
     */
    private static function inspectTarget(string $target): ?array
    {
        clearstatcache(true, $target);
        $stat = @lstat($target);
        if ($stat === false) {
            return null;
        }
        if (($stat['mode'] & 0170000) !== 0100000 ||
            $stat['size'] !== 0 || ($stat['nlink'] ?? 1) !== 1) {
            throw new RuntimeException(
                'macOS target must be a missing path or an empty, unlinked regular file'
            );
        }
        return $stat;
    }

    /** @param array<string,int>|null $original */
    private static function publish(string $stage, string $target, ?array $original): void
    {
        if ($original === null) {
            // Hard-link creation is atomic and fails if any target entry was
            // created concurrently, including a dangling symbolic link.
            // Both files share a directory, so this stays on one filesystem.
            if (!@link($stage, $target)) {
                throw new RuntimeException(
                    'Cannot publish signed Micro executable to a new path without overwriting'
                );
            }
            return;
        }
        $current = self::inspectTarget($target);
        if ($current === null || $current['dev'] !== $original['dev'] ||
            $current['ino'] !== $original['ino']) {
            throw new RuntimeException('macOS target changed during Micro signing');
        }
        if (!@rename($stage, $target)) {
            throw new RuntimeException('Cannot replace the reserved empty Micro target');
        }
    }

    private static function fileSize(string $path): int
    {
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false || $size < 0) {
            throw new RuntimeException('Cannot determine file length for ' . $path);
        }
        return $size;
    }

    private static function streamSize($stream): int
    {
        $stat = fstat($stream);
        if ($stat === false || !isset($stat['size'])) {
            throw new RuntimeException('Cannot determine Micro output length');
        }
        return (int) $stat['size'];
    }

    private static function open(string $path, string $mode)
    {
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            throw new RuntimeException('Cannot open Micro file ' . $path);
        }
        return $stream;
    }

    private static function temporary(string $directory): string
    {
        $path = tempnam($directory, '.rcmaker-micro-');
        if ($path === false) {
            throw new RuntimeException('Cannot create a private Micro temporary file');
        }
        return $path;
    }
}

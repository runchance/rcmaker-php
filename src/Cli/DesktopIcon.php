<?php

declare(strict_types=1);

namespace RC\Cli;

require_once __DIR__ . '/Filesystem.php';

use RuntimeException;

final class DesktopIcon
{
    private const MAX_BYTES = 33554432;
    private const ICNS_TYPES = [
        16 => 'icp4', 32 => 'icp5', 64 => 'icp6',
        128 => 'ic07', 256 => 'ic08', 512 => 'ic09', 1024 => 'ic10',
    ];

    public static function resolve(?string $configured, string $projectPath): string
    {
        $source = $configured === null || $configured === '' ? __DIR__ . '/rc.png'
            : (Filesystem::isAbsolute($configured) ? $configured
                : rtrim($projectPath, '/\\') . '/' . ltrim($configured, '/\\'));
        if (Filesystem::isLinkPath($source) || !is_file($source)) {
            throw new RuntimeException('Desktop icon must be an existing regular file: ' . $source);
        }
        return $source;
    }

    public static function toPng(string $source): string
    {
        $bytes = self::readSource($source);
        return match (strtolower(pathinfo($source, PATHINFO_EXTENSION))) {
            'png' => self::checkPng($bytes),
            'ico' => self::pngFromIco($bytes),
            'icns' => self::pngFromIcns($bytes),
            default => throw new RuntimeException('Desktop icon must be a PNG, ICNS or ICO image: ' . $source),
        };
    }

    public static function toIcns(string $source): string
    {
        if (strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'icns') {
            $bytes = self::readSource($source);
            self::icnsElements($bytes);
            return $bytes;
        }
        $png = self::toPng($source);
        $width = self::pngWidth($png);
        $chunk = self::ICNS_TYPES[$width] . pack('N', 8 + strlen($png)) . $png;
        return 'icns' . pack('N', 8 + strlen($chunk)) . $chunk;
    }

    /** Convert the default PNG mascot to an ICO understood by the native Windows window. */
    public static function toIco(string $source): string
    {
        $bytes = self::toPng($source);
        $width = self::pngWidth($bytes);
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            throw new RuntimeException('Windows Desktop default icon conversion requires the GD extension.');
        }
        $images = self::windowsPngFrames($bytes, $width);
        $header = pack('vvv', 0, 1, count($images));
        $offset = 6 + count($images) * 16;
        $payload = '';
        foreach ($images as $size => $image) {
            $dimension = $size === 256 ? 0 : $size;
            $header .= pack('CCCCvvVV', $dimension, $dimension, 0, 0, 1, 32, strlen($image), $offset);
            $payload .= $image;
            $offset += strlen($image);
        }
        return $header . $payload;
    }

    /** Generate alpha-preserving Windows PNG frames up to the ICO maximum of 256 pixels. */
    private static function windowsPngFrames(string $bytes, int $width): array
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException('Cannot decode the Windows Desktop PNG icon.');
        }
        $sizes = array_values(array_filter([16, 24, 32, 48, 64, 128, 256], static fn(int $size): bool => $size <= $width));
        if ($sizes === []) {
            $sizes = [$width];
        }
        $frames = [];
        foreach ($sizes as $size) {
            $frame = imagecreatetruecolor($size, $size);
            if ($frame === false) {
                throw new RuntimeException('Cannot allocate a Windows Desktop icon frame.');
            }
            imagealphablending($frame, false);
            imagesavealpha($frame, true);
            if (!imagecopyresampled($frame, $image, 0, 0, 0, 0, $size, $size, $width, $width)) {
                throw new RuntimeException('Cannot resize the Windows Desktop icon frame.');
            }
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new RuntimeException('Cannot prepare the Windows Desktop icon frame.');
            }
            try {
                if (!imagepng($frame, $stream, 9) || !rewind($stream)) {
                    throw new RuntimeException('Cannot encode the Windows Desktop icon frame.');
                }
                $png = stream_get_contents($stream);
                if (!is_string($png) || $png === '') {
                    throw new RuntimeException('Cannot read the Windows Desktop icon frame.');
                }
                $frames[$size] = $png;
            } finally {
                fclose($stream);
            }
        }
        return $frames;
    }

    private static function readSource(string $source): string
    {
        if (Filesystem::isLinkPath($source) || !is_file($source)) {
            throw new RuntimeException('Desktop icon is not an existing regular file: ' . $source);
        }
        $size = @filesize($source);
        if (!is_int($size) || $size < 16 || $size > self::MAX_BYTES) {
            throw new RuntimeException('Desktop icon must be 16 bytes to 32 MiB: ' . $source);
        }
        $bytes = @file_get_contents($source);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new RuntimeException('Cannot read complete desktop icon: ' . $source);
        }
        return $bytes;
    }

    private static function checkPng(string $bytes): string
    {
        self::pngWidth($bytes);
        return $bytes;
    }

    private static function pngWidth(string $bytes): int
    {
        $length = strlen($bytes);
        if ($length < 45 || substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n"
            || substr($bytes, 12, 4) !== 'IHDR') {
            throw new RuntimeException('Invalid PNG desktop icon header');
        }
        $position = 8;
        $hasPixels = false;
        $hasEnd = false;
        while ($position < $length) {
            if ($length - $position < 12) {
                throw new RuntimeException('Truncated PNG desktop icon chunk');
            }
            $size = unpack('N', substr($bytes, $position, 4))[1];
            if ($size > $length - $position - 12) {
                throw new RuntimeException('PNG desktop icon chunk exceeds file boundary');
            }
            $type = substr($bytes, $position + 4, 4);
            $data = substr($bytes, $position + 8, $size);
            $crc = substr($bytes, $position + 8 + $size, 4);
            if (!hash_equals($crc, pack('N', crc32($type . $data)))) {
                throw new RuntimeException('PNG desktop icon chunk CRC mismatch');
            }
            if ($position === 8 && ($type !== 'IHDR' || $size !== 13)) {
                throw new RuntimeException('Invalid PNG desktop icon IHDR');
            }
            if ($type === 'IDAT') {
                $hasPixels = true;
            }
            $position += $size + 12;
            if ($type === 'IEND') {
                if ($size !== 0 || $position !== $length) {
                    throw new RuntimeException('Invalid PNG desktop icon end chunk');
                }
                $hasEnd = true;
                break;
            }
        }
        if (!$hasPixels || !$hasEnd) {
            throw new RuntimeException('PNG desktop icon requires IDAT pixels and IEND');
        }
        $dimensions = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
        $width = $dimensions['width'];
        if ($width !== $dimensions['height'] || !isset(self::ICNS_TYPES[$width])) {
            throw new RuntimeException('PNG desktop icon must be square, 16/32/64/128/256/512/1024 pixels');
        }
        return $width;
    }

    private static function icnsElements(string $bytes): array
    {
        $size = strlen($bytes);
        if ($size < 16 || substr($bytes, 0, 4) !== 'icns'
            || unpack('N', substr($bytes, 4, 4))[1] !== $size) {
            throw new RuntimeException('Invalid ICNS desktop icon header');
        }
        $elements = [];
        $position = 8;
        while ($position < $size) {
            if ($size - $position < 8) {
                throw new RuntimeException('Truncated ICNS desktop icon element');
            }
            $length = unpack('N', substr($bytes, $position + 4, 4))[1];
            if ($length < 8 || $length > $size - $position) {
                throw new RuntimeException('Invalid ICNS desktop icon element length');
            }
            $elements[] = substr($bytes, $position + 8, $length - 8);
            $position += $length;
        }
        return $elements;
    }

    private static function pngFromIcns(string $bytes): string
    {
        $best = null;
        $size = 0;
        foreach (self::icnsElements($bytes) as $element) {
            if (substr($element, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                continue;
            }
            try {
                $width = self::pngWidth($element);
                if ($width > $size) {
                    $size = $width;
                    $best = $element;
                }
            } catch (RuntimeException) {
                continue;
            }
        }
        if ($best === null) {
            throw new RuntimeException('ICNS desktop icon has no valid PNG element');
        }
        return $best;
    }

    private static function pngFromIco(string $bytes): string
    {
        $length = strlen($bytes);
        if ($length < 22) {
            throw new RuntimeException('Truncated ICO desktop icon header');
        }
        $header = unpack('vreserved/vtype/vcount', substr($bytes, 0, 6));
        $count = $header['count'];
        if ($header['reserved'] !== 0 || $header['type'] !== 1 || $count < 1
            || $count > 256 || 6 + $count * 16 > $length) {
            throw new RuntimeException('Invalid ICO desktop icon directory');
        }
        $best = null;
        $size = 0;
        for ($index = 0; $index < $count; $index++) {
            $position = 6 + $index * 16;
            $width = ord($bytes[$position]) ?: 256;
            $height = ord($bytes[$position + 1]) ?: 256;
            $entry = unpack('Vlength/Voffset', substr($bytes, $position + 8, 8));
            $offset = $entry['offset'];
            $bytesLength = $entry['length'];
            if ($bytesLength < 45 || $offset < 6 + $count * 16
                || $offset > $length || $bytesLength > $length - $offset) {
                continue;
            }
            $image = substr($bytes, $offset, $bytesLength);
            if (substr($image, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                continue;
            }
            try {
                $imageWidth = self::pngWidth($image);
                if ($imageWidth === $width && $imageWidth === $height && $imageWidth > $size) {
                    $size = $imageWidth;
                    $best = $image;
                }
            } catch (RuntimeException) {
                continue;
            }
        }
        if ($best === null) {
            throw new RuntimeException('ICO desktop icon has no valid PNG frame (DIB-only ICO is unsupported)');
        }
        return $best;
    }
}

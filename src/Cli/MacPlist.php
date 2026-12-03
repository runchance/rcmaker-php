<?php

declare(strict_types=1);

namespace RC\Cli;

use DOMDocument;
use DOMElement;
use RuntimeException;

/** Binary property-list data, distinct from a plist string. */
final class MacPlistData
{
    public function __construct(public readonly string $bytes) {}
}

/** Minimal, bounded XML/binary property-list codec for Apple bundle metadata. */
final class MacPlist
{
    private const MAX_BYTES = 33554432;
    private const MAX_DEPTH = 64;

    public static function data(string $bytes): MacPlistData
    {
        return new MacPlistData($bytes);
    }

    public static function read(string $path): mixed
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes)) {
            throw new RuntimeException('Cannot read macOS property list: ' . $path);
        }
        return self::decode($bytes);
    }

    public static function decode(string $bytes): mixed
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('macOS property list exceeds 32 MiB');
        }
        return str_starts_with($bytes, 'bplist00')
            ? self::decodeBinary($bytes)
            : self::decodeXml($bytes);
    }

    public static function encode(array $dictionary): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" '
            . '"http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . '<plist version="1.0">' . "\n"
            . self::writeValue($dictionary, 0, false) . "\n</plist>\n";
    }

    private static function decodeXml(string $bytes): mixed
    {
        if (!class_exists(DOMDocument::class)) {
            throw new RuntimeException('PHP DOM extension is required for XML macOS property lists');
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$document->loadXML($bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
                || $document->documentElement?->tagName !== 'plist') {
                throw new RuntimeException('Invalid XML macOS property list');
            }
            $root = self::children($document->documentElement);
            if (count($root) !== 1) {
                throw new RuntimeException('Property list must contain exactly one root value');
            }
            return self::readXmlValue($root[0], 0);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return DOMElement[] */
    private static function children(DOMElement $element): array
    {
        $result = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $result[] = $child;
            }
        }
        return $result;
    }

    private static function readXmlValue(DOMElement $element, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Property list nesting exceeds maximum depth');
        }
        switch ($element->tagName) {
            case 'dict':
                $values = self::children($element);
                if (count($values) % 2 !== 0) {
                    throw new RuntimeException('Property list dictionary has unmatched key');
                }
                $result = [];
                for ($i = 0; $i < count($values); $i += 2) {
                    if ($values[$i]->tagName !== 'key') {
                        throw new RuntimeException('Invalid property list dictionary key');
                    }
                    $key = $values[$i]->textContent;
                    if (array_key_exists($key, $result)) {
                        throw new RuntimeException('Duplicate property list dictionary key: ' . $key);
                    }
                    $result[$key] = self::readXmlValue($values[$i + 1], $depth + 1);
                }
                return $result;
            case 'array':
                return array_map(static fn (DOMElement $child) => self::readXmlValue($child, $depth + 1), self::children($element));
            case 'string':
            case 'key':
            case 'date':
                return $element->textContent;
            case 'data':
                $text = preg_replace('/\s+/', '', $element->textContent);
                $decoded = base64_decode((string) $text, true);
                if ($decoded === false) {
                    throw new RuntimeException('Invalid base64 data in property list');
                }
                return new MacPlistData($decoded);
            case 'true':
                return true;
            case 'false':
                return false;
            case 'integer':
                $value = trim($element->textContent);
                if (!preg_match('/^-?(0x[0-9a-f]+|[0-9]+)$/i', $value)) {
                    throw new RuntimeException('Invalid property list integer');
                }
                return (int) $value;
            case 'real':
                if (!is_numeric(trim($element->textContent))) {
                    throw new RuntimeException('Invalid property list real number');
                }
                return (float) $element->textContent;
            default:
                throw new RuntimeException('Unsupported XML property list type: ' . $element->tagName);
        }
    }

    private static function writeValue(mixed $value, int $depth, bool $list): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Property list nesting exceeds maximum depth');
        }
        $pad = str_repeat("\t", $depth);
        if ($value instanceof MacPlistData) {
            return $pad . '<data>' . base64_encode($value->bytes) . '</data>';
        }
        if (is_bool($value)) {
            return $pad . ($value ? '<true/>' : '<false/>');
        }
        if (is_string($value)) {
            if (!preg_match('//u', $value)) {
                throw new RuntimeException('Invalid UTF-8 text in property list');
            }
            return $pad . '<string>' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</string>';
        }
        if (is_int($value)) {
            return $pad . '<integer>' . $value . '</integer>';
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new RuntimeException('Non-finite property list real number');
            }
            return $pad . '<real>' . $value . '</real>';
        }
        if (!is_array($value)) {
            throw new RuntimeException('Unsupported value type in macOS property list');
        }
        if ($list) {
            $children = [];
            foreach ($value as $item) {
                $children[] = self::writeValue($item, $depth + 1, is_array($item) && array_is_list($item) && $item !== []);
            }
            return $pad . '<array>' . ($children === [] ? '' : "\n" . implode("\n", $children) . "\n" . $pad) . '</array>';
        }
        ksort($value, SORT_STRING);
        $children = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || !preg_match('//u', $key)) {
                throw new RuntimeException('Invalid property list dictionary key');
            }
            $children[] = str_repeat("\t", $depth + 1) . '<key>'
                . htmlspecialchars($key, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</key>'
                . "\n" . self::writeValue($item, $depth + 1, is_array($item) && array_is_list($item) && $item !== []);
        }
        return $pad . '<dict>' . ($children === [] ? '' : "\n" . implode("\n", $children) . "\n" . $pad) . '</dict>';
    }

    private static function readUInt(string $bytes): int
    {
        $value = 0;
        foreach (str_split($bytes) as $byte) {
            if ($value > intdiv(PHP_INT_MAX - ord($byte), 256)) {
                throw new RuntimeException('Binary plist integer overflows PHP integer range');
            }
            $value = ($value << 8) | ord($byte);
        }
        return $value;
    }

    private static function slice(string $bytes, int $start, int $length): string
    {
        if ($start < 0 || $length < 0 || $start > strlen($bytes) - $length) {
            throw new RuntimeException('Binary plist contains an invalid offset or length');
        }
        return substr($bytes, $start, $length);
    }

    private static function decodeBinary(string $bytes): mixed
    {
        $length = strlen($bytes);
        if ($length < 40) {
            throw new RuntimeException('Truncated binary property list');
        }
        $tail = substr($bytes, -32);
        $offsetSize = ord($tail[6]);
        $refSize = ord($tail[7]);
        if ($offsetSize < 1 || $offsetSize > 8 || $refSize < 1 || $refSize > 8) {
            throw new RuntimeException('Invalid binary property list sizes');
        }
        $count = self::readUInt(substr($tail, 8, 8));
        $root = self::readUInt(substr($tail, 16, 8));
        $table = self::readUInt(substr($tail, 24, 8));
        if ($count < 1 || $count > 100000 || $root >= $count
            || $table < 8 || $table > $length - 32
            || $count > intdiv($length - 32 - $table, $offsetSize)) {
            throw new RuntimeException('Invalid binary property list object table');
        }
        $offsets = [];
        for ($i = 0; $i < $count; $i++) {
            $offsets[] = self::readUInt(self::slice($bytes, $table + $i * $offsetSize, $offsetSize));
            if ($offsets[$i] < 8 || $offsets[$i] >= $table) {
                throw new RuntimeException('Invalid binary property list object offset');
            }
        }
        $cache = [];
        $active = [];
        $decode = static function (int $object, int $depth) use (&$decode, &$cache, &$active, $bytes, $offsets, $refSize, $count, $table): mixed {
            if ($depth > self::MAX_DEPTH || $object < 0 || $object >= $count || isset($active[$object])) {
                throw new RuntimeException('Invalid recursive binary property list reference');
            }
            if (array_key_exists($object, $cache)) {
                return $cache[$object];
            }
            $active[$object] = true;
            try {
                $pos = $offsets[$object];
                $marker = ord(self::slice($bytes, $pos, 1));
                $type = $marker >> 4;
                $nibble = $marker & 15;
                ++$pos;
                if ($type === 0) {
                    $value = match ($marker) {
                        0x00 => null, 0x08 => false, 0x09 => true,
                        default => throw new RuntimeException('Unsupported binary plist simple object'),
                    };
                } elseif ($type === 1) {
                    $size = 1 << $nibble;
                    if ($size > 8) {
                        throw new RuntimeException('Binary property list integer is too wide');
                    }
                    $raw = self::slice($bytes, $pos, $size);
                    if ($size === 8 && (ord($raw[0]) & 0x80) !== 0) {
                        $value = unpack('q', strrev($raw))[1];
                    } else {
                        $value = self::readUInt($raw);
                    }
                } elseif ($type === 2 || $type === 3) {
                    $size = 1 << $nibble;
                    if (!in_array($size, [4, 8], true) || ($type === 3 && $size !== 8)) {
                        throw new RuntimeException('Unsupported binary property list number');
                    }
                    $value = unpack($size === 8 ? 'E' : 'G', self::slice($bytes, $pos, $size))[1];
                    if ($type === 3) {
                        $value = gmdate('Y-m-d\TH:i:s\Z', (int) ($value + 978307200));
                    }
                } elseif (in_array($type, [4, 5, 6, 10, 13], true)) {
                    $number = $nibble;
                    if ($nibble === 15) {
                        $intMarker = ord(self::slice($bytes, $pos++, 1));
                        if (($intMarker >> 4) !== 1 || ($intMarker & 15) > 3) {
                            throw new RuntimeException('Invalid extended binary plist length');
                        }
                        $size = 1 << ($intMarker & 15);
                        $number = self::readUInt(self::slice($bytes, $pos, $size));
                        $pos += $size;
                    }
                    if ($number > self::MAX_BYTES) {
                        throw new RuntimeException('Binary property list object exceeds maximum length');
                    }
                    if ($type === 4) {
                        $value = new MacPlistData(self::slice($bytes, $pos, $number));
                    } elseif ($type === 5) {
                        $value = self::slice($bytes, $pos, $number);
                    } elseif ($type === 6) {
                        $raw = self::slice($bytes, $pos, $number * 2);
                        if (function_exists('iconv')) {
                            $converted = @iconv('UTF-16BE', 'UTF-8', $raw);
                            if (!is_string($converted)) {
                                throw new RuntimeException('Invalid UTF-16 binary plist string');
                            }
                            $value = $converted;
                        } else {
                            $value = self::utf16ToUtf8($raw);
                        }
                    } else {
                        $refs = [];
                        $refCount = $type === 13 ? $number * 2 : $number;
                        for ($i = 0; $i < $refCount; $i++) {
                            $refs[] = self::readUInt(self::slice($bytes, $pos + $i * $refSize, $refSize));
                        }
                        $value = [];
                        if ($type === 10) {
                            foreach ($refs as $ref) {
                                $value[] = $decode($ref, $depth + 1);
                            }
                        } else {
                            for ($i = 0; $i < $number; $i++) {
                                $key = $decode($refs[$i], $depth + 1);
                                if (!is_string($key) || array_key_exists($key, $value)) {
                                    throw new RuntimeException('Invalid binary plist dictionary key');
                                }
                                $value[$key] = $decode($refs[$i + $number], $depth + 1);
                            }
                        }
                    }
                } else {
                    throw new RuntimeException('Unsupported binary property list object type ' . $type);
                }
                return $cache[$object] = $value;
            } finally {
                unset($active[$object]);
            }
        };
        return $decode($root, 0);
    }

    private static function utf16ToUtf8(string $raw): string
    {
        $result = '';
        $count = strlen($raw);
        for ($i = 0; $i < $count; $i += 2) {
            $code = (ord($raw[$i]) << 8) | ord($raw[$i + 1]);
            if ($code >= 0xd800 && $code <= 0xdbff) {
                if ($i + 3 >= $count) {
                    throw new RuntimeException('Truncated UTF-16 surrogate pair');
                }
                $next = (ord($raw[$i + 2]) << 8) | ord($raw[$i + 3]);
                if ($next < 0xdc00 || $next > 0xdfff) {
                    throw new RuntimeException('Invalid UTF-16 surrogate pair');
                }
                $code = 0x10000 + (($code - 0xd800) << 10) + $next - 0xdc00;
                $i += 2;
            } elseif ($code >= 0xdc00 && $code <= 0xdfff) {
                throw new RuntimeException('Unexpected UTF-16 low surrogate');
            }
            if ($code < 0x80) {
                $result .= chr($code);
            } elseif ($code < 0x800) {
                $result .= chr(0xc0 | ($code >> 6)) . chr(0x80 | ($code & 0x3f));
            } elseif ($code < 0x10000) {
                $result .= chr(0xe0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3f)) . chr(0x80 | ($code & 0x3f));
            } else {
                $result .= chr(0xf0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3f))
                    . chr(0x80 | (($code >> 6) & 0x3f)) . chr(0x80 | ($code & 0x3f));
            }
        }
        return $result;
    }
}

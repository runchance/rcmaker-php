<?php

declare(strict_types=1);

namespace RC\Helper;

/**
 * Prepare public DTO properties for PHP 8.6 http_build_query() without changing
 * scalar, enum or URL encoding behavior. No input object or array is modified.
 */
final class HttpQueryParameters
{
    public static function encode(array $query, int $encoding = PHP_QUERY_RFC1738): string
    {
        if (PHP_VERSION_ID < 80600) {
            return http_build_query($query, '', '&', $encoding);
        }
        // Common flat queries can use native encoding without allocating a
        // WeakMap or copying a DTO graph.
        $flat = true;
        foreach ($query as $value) {
            if (!is_scalar($value) && $value !== null) {
                $flat = false;
                break;
            }
        }
        if ($flat) {
            return http_build_query($query, '', '&', $encoding);
        }

        $ambiguous = false;
        $normalized = self::expand($query, new \WeakMap(), [], [], $ambiguous);
        if (!$ambiguous) {
            return http_build_query($normalized, '', '&', $encoding);
        }

        // Distinct arrays can have identical values and reference IDs. Preserve the
        // native recursion/alias rules for that rare graph, filtering only the
        // PHP 8.6 deprecation that prompted this adapter.
        $previous = null;
        $previous = set_error_handler(static function (
            int $severity, string $message, string $file, int $line
        ) use (&$previous) {
            if ($severity === E_DEPRECATED
                && str_starts_with($message, 'http_build_query(): object values within argument #1')) {
                return true;
            }
            return $previous === null ? false : $previous($severity, $message, $file, $line);
        });
        try {
            return http_build_query($query, '', '&', $encoding);
        } finally {
            restore_error_handler();
        }
    }

    private static function expand(
        array $query, \WeakMap $objects, array $references, array $parents, bool &$ambiguous
    ): array
    {
        $parents[] = $query;
        $normalized = [];
        foreach ($query as $key => $value) {
            // The native encoder treats BackedEnum as a scalar and raises for UnitEnum.
            if ($value instanceof \UnitEnum) {
                $normalized[$key] = $value;
                continue;
            }
            if (is_object($value)) {
                if (isset($objects[$value])) {
                    continue;
                }
                $objects[$value] = true;
                try {
                    // This neutral class scope exposes only the object's public properties.
                    $normalized[$key] = self::expand(get_object_vars($value), $objects, $references, $parents, $ambiguous);
                } finally {
                    unset($objects[$value]);
                }
                continue;
            }
            if (!is_array($value)) {
                $normalized[$key] = $value;
                continue;
            }
            $reference = \ReflectionReference::fromArrayElement($query, $key)?->getId();
            if ($reference !== null) {
                if (self::matchesParent($value, $parents)) {
                    $ambiguous = true;
                    return $normalized;
                }
                if (isset($references[$reference])) {
                    continue;
                }
                $references[$reference] = true;
            }
            $normalized[$key] = self::expand($value, $objects, $references, $parents, $ambiguous);
            if ($reference !== null) {
                unset($references[$reference]);
            }
            if ($ambiguous) { return $normalized; }
        }
        return $normalized;
    }

    /**
     * A by-value wrapper around a recursive array retains the original self
     * reference. Match that referenced node against the unmodified ancestors.
     */
    private static function matchesParent(array $candidate, array $parents): bool
    {
        foreach ($parents as $parent) {
            if (array_keys($candidate) !== array_keys($parent)) {
                continue;
            }
            foreach ($parent as $key => $value) {
                $other = $candidate[$key];
                if (is_array($value) || is_array($other)) {
                    if (!is_array($value) || !is_array($other)
                        || \ReflectionReference::fromArrayElement($parent, $key)?->getId()
                            !== \ReflectionReference::fromArrayElement($candidate, $key)?->getId()) {
                        continue 2;
                    }
                } elseif ($value !== $other) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }
}

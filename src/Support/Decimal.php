<?php

namespace ESolution\Inventory\Support;

/**
 * Exact decimal math (bcmath) for quantities and money, matching the decimal(24,6) columns.
 * Values are numeric strings; results are rounded half-up (away from zero) to SCALE unless a scale is given.
 */
final class Decimal
{
    public const SCALE = 6;

    /** Division and other intermediate results keep this scale before the final rounding. */
    public const INTERMEDIATE_SCALE = 12;

    /** Normalise int, float or a plain numeric string; rejects NaN, INF, scientific notation and non-numbers. */
    public static function of(mixed $value, int $scale = self::SCALE): string
    {
        return self::round(self::parse($value), $scale);
    }

    public static function add(mixed $a, mixed $b, int $scale = self::SCALE): string
    {
        return self::round(bcadd(self::parse($a), self::parse($b), self::INTERMEDIATE_SCALE), $scale);
    }

    public static function sub(mixed $a, mixed $b, int $scale = self::SCALE): string
    {
        return self::round(bcsub(self::parse($a), self::parse($b), self::INTERMEDIATE_SCALE), $scale);
    }

    public static function mul(mixed $a, mixed $b, int $scale = self::SCALE): string
    {
        return self::round(bcmul(self::parse($a), self::parse($b), self::INTERMEDIATE_SCALE + self::SCALE), $scale);
    }

    public static function div(mixed $a, mixed $b, int $scale = self::SCALE): string
    {
        $divisor = self::parse($b);
        if (bccomp($divisor, '0', self::INTERMEDIATE_SCALE) === 0) {
            throw new \DomainException('Division by zero.');
        }

        return self::round(bcdiv(self::parse($a), $divisor, self::INTERMEDIATE_SCALE + self::SCALE), $scale);
    }

    public static function cmp(mixed $a, mixed $b): int
    {
        return bccomp(self::parse($a), self::parse($b), self::INTERMEDIATE_SCALE);
    }

    public static function min(mixed $a, mixed $b): string
    {
        return self::cmp($a, $b) <= 0 ? self::of($a) : self::of($b);
    }

    public static function max(mixed $a, mixed $b): string
    {
        return self::cmp($a, $b) >= 0 ? self::of($a) : self::of($b);
    }

    public static function abs(mixed $value): string
    {
        return ltrim(self::of($value), '-');
    }

    /** @param iterable<mixed> $values */
    public static function sum(iterable $values): string
    {
        $total = '0';
        foreach ($values as $value) {
            $total = bcadd($total, self::parse($value ?? 0), self::INTERMEDIATE_SCALE);
        }

        return self::round($total);
    }

    /** Half-up (away from zero) rounding of a bcmath-parsable string. */
    public static function round(string $value, int $scale = self::SCALE): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        $rounded = bcadd($value, str_starts_with($value, '-') ? '-' . $half : $half, $scale);

        // bcmath may return "-0.000000"
        return preg_match('/^-0(\.0+)?$/', $rounded) === 1 ? ltrim($rounded, '-') : $rounded;
    }

    private static function parse(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new \DomainException('Quantities and amounts must be finite numbers.');
            }
            // Shortest digits that round-trip (123456789.123457, not ...1234569998), then 10 decimals so
            // binary noise such as 0.1 + 0.2 = 0.30000000000000004 drops out.
            for ($precision = 15; $precision < 17 && sprintf("%.{$precision}G", $value) != $value; $precision++);
            $digits = sprintf("%.{$precision}G", $value);

            return self::round(str_contains($digits, 'E') ? sprintf('%.10F', $value) : $digits, 10);
        }
        if (! is_string($value) || preg_match('/^\s*([+-]?)(\d+(?:\.\d*)?|\.\d+)\s*$/', $value, $match) !== 1) {
            throw new \DomainException('Quantities and amounts must be plain decimal numbers.');
        }

        $digits = rtrim($match[2], '.');

        return ($match[1] === '-' ? '-' : '') . (str_starts_with($digits, '.') ? '0' : '') . $digits;
    }
}

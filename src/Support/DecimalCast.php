<?php

namespace ESolution\Inventory\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Decimal column as a 6-decimal string on every driver (SQLite returns floats; MySQL/PostgreSQL strings).
 * Laravel's own "decimal:6" cast stringifies floats at PHP's 14-digit precision first, which loses
 * digits of large SQLite values (617283945.617285 -> 617283945.61729), so this parses via Decimal::of.
 *
 * @implements CastsAttributes<string|null, int|float|string|null>
 */
final class DecimalCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Decimal::of($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Decimal::of($value);
    }
}

<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * @implements CastsAttributes<CarbonImmutable|null, DateTimeInterface|string|null>
 */
final class UtcDateTime implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : self::parse($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::parse($value)->utc()->format($model->getDateFormat());
    }

    private static function parse(mixed $value): CarbonImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc(),
            is_string($value) => CarbonImmutable::parse($value, 'UTC')->utc(),
            default => throw new InvalidArgumentException('Billing dates must be date objects or strings.'),
        };
    }
}

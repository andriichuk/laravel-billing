<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class BillingModels
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $default
     * @return class-string<T>
     */
    public static function resolve(string $key, string $default): string
    {
        $configured = config("billing.models.{$key}", $default);
        if (! is_string($configured) || ! is_a($configured, $default, true)) {
            throw new LogicException("Configured billing model [{$key}] must extend {$default}.");
        }

        return $configured;
    }
}

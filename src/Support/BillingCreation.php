<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Support;

use Andriichuk\LaravelBilling\Exceptions\BillingConflict;
use Andriichuk\LaravelBilling\Exceptions\InvalidBillingPayload;
use Andriichuk\LaravelBilling\Exceptions\PaymentDeclined;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

final class BillingCreation
{
    /**
     * @template T of Model
     * @template TResponse
     *
     * @param  T  $prototype
     * @param  array<mixed>  $input
     * @param  Closure(): (T|null)  $existing
     * @param  Closure(string): TResponse  $request
     * @param  Closure(TResponse): T  $project
     * @return T
     */
    public function run(Model $prototype, string $slot, ?string $key, array $input, Closure $existing, Closure $request, Closure $project): Model
    {
        if ($key !== null && trim($key) === '') {
            throw InvalidBillingPayload::because('An idempotency key cannot be empty.');
        }

        $connection = $prototype->getConnection();
        if ($connection->transactionLevel() > 0) {
            throw new BillingConflict('Commit the billing database transaction before creating a provider resource.');
        }
        $operations = $connection->table('billing_creation_operations');
        $fingerprint = hash('sha256', serialize($input));
        $explicitId = $key === null ? null : hash('sha256', $slot.':'.$key);
        $claim = (string) Str::uuid();
        $now = now()->utc();
        try {
            $operation = $connection->transaction(function () use ($operations, $prototype, $existing, $explicitId, $slot, $fingerprint, $claim, $now): string|Model {
                $saved = $explicitId === null ? null : (clone $operations)->where('id', $explicitId)->lockForUpdate()->first();
                if ($saved !== null && is_string($saved->model_key)) {
                    $this->assertInput($saved->fingerprint, $fingerprint);
                    $model = $prototype->newQuery()->whereKey($saved->model_key)->first();
                    if ($model === null) {
                        throw new BillingConflict('The completed billing operation refers to a resource that no longer exists.');
                    }

                    return $model;
                }

                $pending = (clone $operations)->where('slot', $slot)->lockForUpdate()->first();
                $leaseUntil = $now->copy()->addMinutes(5)->format('Y-m-d H:i:s');
                if ($pending === null) {
                    $model = $existing();
                    if ($model !== null) {
                        return $model;
                    }
                    $id = $explicitId ?? hash('sha256', (string) Str::uuid());
                    (clone $operations)->insert([
                        'id' => $id, 'slot' => $slot, 'fingerprint' => $fingerprint,
                        'claim' => $claim, 'lease_until' => $leaseUntil,
                    ]);

                    return $id;
                }

                $this->assertInput($pending->fingerprint, $fingerprint);
                if (! is_string($pending->id)
                    || ($explicitId !== null && $pending->id !== $explicitId)) {
                    throw new BillingConflict('A different create operation already reserved this billing slot.');
                }
                if (is_string($pending->lease_until) && $pending->lease_until > $now->format('Y-m-d H:i:s')) {
                    throw new BillingConflict('A create operation is in progress for this billing slot.');
                }
                (clone $operations)->where('id', $pending->id)->update(['claim' => $claim, 'lease_until' => $leaseUntil]);

                return $pending->id;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new BillingConflict('A concurrent create operation reserved this billing slot.');
        }
        if ($operation instanceof Model) {
            return $operation;
        }

        $id = $operation;
        $owned = (clone $operations)->where('id', $id)->where('claim', $claim);
        try {
            $response = $request($id);
        } catch (PaymentDeclined|InvalidBillingPayload $exception) {
            $owned->delete();
            throw $exception;
        } catch (Throwable $exception) {
            $owned->update(['claim' => null, 'lease_until' => null]);
            throw $exception;
        }

        try {
            return $connection->transaction(function () use ($owned, $project, $response): Model {
                if ((clone $owned)->lockForUpdate()->first() === null) {
                    throw new BillingConflict('The create operation lease expired before the projection could be saved.');
                }
                $model = $project($response);
                $modelKey = $model->getKey();
                if (! is_int($modelKey) && ! is_string($modelKey)) {
                    throw new BillingConflict('The new billing resource has no scalar model key.');
                }
                $owned->update(['slot' => null, 'claim' => null, 'lease_until' => null, 'model_key' => (string) $modelKey]);

                return $model;
            }, 3);
        } catch (Throwable $exception) {
            $owned->update(['claim' => null, 'lease_until' => null]);
            throw $exception;
        }
    }

    /**
     * @param  list<string>  $components
     */
    public static function slot(array $components): string
    {
        return hash('sha256', serialize($components));
    }

    private function assertInput(mixed $expected, string $fingerprint): void
    {
        if ($expected !== $fingerprint) {
            throw new BillingConflict('A create operation already reserved this billing slot with different input.');
        }
    }
}

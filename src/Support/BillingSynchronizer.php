<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Support;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\Contracts\ManagesCustomers;
use Andriichuk\LaravelBilling\Contracts\ManagesSubscriptions;
use Andriichuk\LaravelBilling\Contracts\ManagesTransactions;
use Andriichuk\LaravelBilling\Data\CustomerData;
use Andriichuk\LaravelBilling\Data\Events\NormalizedEvent;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionUpdated as NormalizedSubscriptionUpdated;
use Andriichuk\LaravelBilling\Data\Events\TransactionUpdated as NormalizedTransactionUpdated;
use Andriichuk\LaravelBilling\Data\SubscriptionData;
use Andriichuk\LaravelBilling\Data\TransactionData;
use Andriichuk\LaravelBilling\Events\SubscriptionUpdated;
use Andriichuk\LaravelBilling\Events\TransactionUpdated;
use Andriichuk\LaravelBilling\Exceptions\BillingConflict;
use Andriichuk\LaravelBilling\Exceptions\BillingResourceNotFound;
use Andriichuk\LaravelBilling\Exceptions\InvalidBillingPayload;
use Andriichuk\LaravelBilling\Exceptions\ProjectionChanged;
use Andriichuk\LaravelBilling\Models\Customer;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Models\Transaction;
use Andriichuk\LaravelBilling\ValueObjects\CustomerReference;
use Andriichuk\LaravelBilling\ValueObjects\SubscriptionReference;
use Andriichuk\LaravelBilling\ValueObjects\TransactionReference;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Throwable;

final class BillingSynchronizer
{
    public function __construct(private readonly Dispatcher $events) {}

    public function customer(Model $billable, string $driver, CustomerData $data, ?int $observed = null): Customer
    {
        $class = BillingModels::resolve('customer', Customer::class);

        return $this->write(new $class, $driver, $data->reference->id, $billable, $this->customerAttributes($data), $data->providerVersion, $observed);
    }

    public function subscription(Model $billable, string $driver, SubscriptionData $data, ?NormalizedEvent $source = null, bool $force = false, ?int $observed = null, bool $notify = true): Subscription
    {
        $class = BillingModels::resolve('subscription', Subscription::class);
        $model = $this->write(new $class, $driver, $data->reference->id, $billable, $this->subscriptionAttributes($data), $data->providerVersion, $observed);
        if ($notify) {
            $this->subscriptionUpdated($model, $source ?? new NormalizedSubscriptionUpdated($data->reference->id), $this->hasProjectionChanges($model), $force);
        }

        return $model;
    }

    public function transaction(Model $billable, string $driver, TransactionData $data, ?NormalizedEvent $source = null, bool $force = false, ?int $observed = null, bool $notify = true): Transaction
    {
        $class = BillingModels::resolve('transaction', Transaction::class);
        $model = $this->write(new $class, $driver, $data->reference->id, $billable, $this->transactionAttributes($data), $data->providerVersion, $observed);
        if ($notify) {
            $this->transactionUpdated($model, $source ?? new NormalizedTransactionUpdated($data->reference->id), $this->hasProjectionChanges($model), $force);
        }

        return $model;
    }

    public function hasProjectionChanges(Model $model): bool
    {
        $internal = array_filter([
            'current_slot', 'provider_version', 'projection_version', $model->getUpdatedAtColumn(),
        ], is_string(...));

        return $model->wasRecentlyCreated || array_diff_key($model->getChanges(), array_flip($internal)) !== [];
    }

    public function subscriptionUpdated(Subscription $subscription, NormalizedEvent $source, bool $changed, bool $force = false): void
    {
        if ($changed || $force) {
            $this->notify($subscription, new SubscriptionUpdated($subscription, $source));
        }
    }

    public function transactionUpdated(Transaction $transaction, NormalizedEvent $source, bool $changed, bool $force = false): void
    {
        if ($changed || $force) {
            $this->notify($transaction, new TransactionUpdated($transaction, $source));
        }
    }

    private function notify(Model $model, object $event): void
    {
        $dispatch = function () use ($event): void {
            try {
                $this->events->dispatch($event);
            } catch (Throwable $exception) {
                report($exception);
            }
        };
        $connection = $model->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($dispatch);
        } else {
            $dispatch();
        }
    }

    public function customerWouldChange(Model $billable, string $driver, CustomerData $data): bool
    {
        return $this->wouldChange($this->prototype('customer'), $driver, $data->reference->id, $billable, $this->customerAttributes($data), $data->providerVersion);
    }

    public function subscriptionWouldChange(Model $billable, string $driver, SubscriptionData $data): bool
    {
        return $this->wouldChange($this->prototype('subscription'), $driver, $data->reference->id, $billable, $this->subscriptionAttributes($data), $data->providerVersion);
    }

    public function transactionWouldChange(Model $billable, string $driver, TransactionData $data): bool
    {
        return $this->wouldChange($this->prototype('transaction'), $driver, $data->reference->id, $billable, $this->transactionAttributes($data), $data->providerVersion);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function wouldChange(Model $prototype, string $driver, string $reference, Model $billable, array $attributes, ?int $providerVersion): bool
    {
        $model = $this->resource($prototype, $driver, $reference)->first();
        if ($model === null) {
            return true;
        }

        $this->assertOwner($model, ['billable_type' => $billable->getMorphClass(), 'billable_id' => $this->key($billable)]);
        $current = $model->getAttribute('provider_version');
        if ($providerVersion !== null && is_numeric($current) && $providerVersion <= (int) $current) {
            return false;
        }
        if ($model instanceof Subscription) {
            unset($attributes['type']);
        }

        return $model->fill($attributes)->isDirty();
    }

    /**
     * @return array<string, mixed>
     */
    private function customerAttributes(CustomerData $data): array
    {
        return [
            'name' => $data->name,
            'email' => $data->email,
            'trial_ends_at' => $data->trialEndsAt,
            'provider_data' => $data->rawProviderData(),
            'metadata' => $data->metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionAttributes(SubscriptionData $data): array
    {
        return [
            'type' => $data->type,
            'provider_customer_id' => $data->customerId,
            'provider_product_id' => $data->productId,
            'provider_price_id' => $data->priceId,
            'status' => $data->status,
            'quantity' => $data->quantity,
            'currency' => $data->recurringAmount?->currency,
            'recurring_amount' => $data->recurringAmount?->amount,
            'billing_interval' => $data->billingInterval,
            'billing_interval_count' => $data->billingIntervalCount,
            'auto_renew' => $data->autoRenew,
            'trial_ends_at' => $data->trialEndsAt,
            'next_charge_at' => $data->nextChargeAt,
            'ends_at' => $data->endsAt,
            'paused_at' => $data->pausedAt,
            'provider_data' => $data->rawProviderData(),
            'metadata' => $data->metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionAttributes(TransactionData $data): array
    {
        return [
            'provider_subscription_id' => $data->subscriptionId,
            'type' => $data->type,
            'status' => $data->status,
            'amount' => $data->amount?->amount,
            'currency' => $data->amount?->currency,
            'billed_at' => $data->billedAt,
            'provider_data' => $data->rawProviderData(),
            'metadata' => $data->metadata,
        ];
    }

    public function prototype(string $type): Customer|Subscription|Transaction
    {
        $class = match ($type) {
            'customer' => BillingModels::resolve('customer', Customer::class),
            'subscription' => BillingModels::resolve('subscription', Subscription::class),
            'transaction' => BillingModels::resolve('transaction', Transaction::class),
            default => throw InvalidBillingPayload::because('Unknown billing resource type.'),
        };

        return new $class;
    }

    /**
     * @return ($data is CustomerData ? Customer : ($data is SubscriptionData ? Subscription : Transaction))
     */
    public function project(Model $billable, string $driver, CustomerData|SubscriptionData|TransactionData $data, ?int $observed = null, bool $notify = true, bool $force = false): Customer|Subscription|Transaction
    {
        return match (true) {
            $data instanceof CustomerData => $this->customer($billable, $driver, $data, $observed),
            $data instanceof SubscriptionData => $this->subscription($billable, $driver, $data, force: $force, observed: $observed, notify: $notify),
            $data instanceof TransactionData => $this->transaction($billable, $driver, $data, force: $force, observed: $observed, notify: $notify),
        };
    }

    /**
     * When a webhook won the race, refresh the projection without repeating the provider mutation.
     *
     * @return ($data is CustomerData ? Customer : ($data is SubscriptionData ? Subscription : Transaction))
     */
    public function projectAfterRequest(Model $billable, string $driver, CustomerData|SubscriptionData|TransactionData $data, int $observed, bool $force = false): Customer|Subscription|Transaction
    {
        try {
            return $this->project($billable, $driver, $data, $observed, force: $force);
        } catch (ProjectionChanged) {
            return match (true) {
                $data instanceof CustomerData => $this->refresh($billable, $driver, 'customer', $data, $data->reference->id, $force),
                $data instanceof SubscriptionData => $this->refresh($billable, $driver, 'subscription', $data, $data->reference->id, $force),
                $data instanceof TransactionData => $this->refresh($billable, $driver, 'transaction', $data, $data->reference->id, $force),
            };
        }
    }

    /**
     * @return ($original is CustomerData ? Customer : ($original is SubscriptionData ? Subscription : Transaction))
     */
    private function refresh(Model $billable, string $driver, string $type, CustomerData|SubscriptionData|TransactionData $original, string $reference, bool $force): Customer|Subscription|Transaction
    {
        $prototype = $this->prototype($type);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $current = $this->resource($prototype, $driver, $reference)->first();
            if ($current === null) {
                throw new ProjectionChanged('The billing resource changed during provider synchronization.');
            }
            $observed = $this->version($current);
            $data = $this->retrieve($driver, $prototype, $reference);
            if ($data::class !== $original::class) {
                throw InvalidBillingPayload::because('The provider returned a different resource type.');
            }
            try {
                return $this->project($billable, $driver, $data, $observed, force: $force);
            } catch (ProjectionChanged) {
                // Retry a read against the updated projection.
            }
        }

        throw new ProjectionChanged('The billing resource changed during three provider refresh attempts.');
    }

    public function billable(mixed $type, mixed $id): Model
    {
        if (! is_string($type) || (! is_string($id) && ! is_int($id))) {
            throw new BillingResourceNotFound('The billing resource must identify its billable model.');
        }
        $class = Relation::getMorphedModel($type) ?? $type;
        if (! is_a($class, Model::class, true)) {
            throw new BillingResourceNotFound('The billing resource has an invalid billable type.');
        }

        return $class::query()->find($id) ?? throw new BillingResourceNotFound('The billing resource has no matching billable model.');
    }

    public function relatedOwner(string $driver, mixed $customerId, mixed $subscriptionId): Customer|Subscription|null
    {
        if (is_string($customerId)) {
            $class = BillingModels::resolve('customer', Customer::class);

            return $this->resource(new $class, $driver, $customerId)->first();
        }
        if (is_string($subscriptionId)) {
            $class = BillingModels::resolve('subscription', Subscription::class);

            return $this->resource(new $class, $driver, $subscriptionId)->first();
        }

        return null;
    }

    /**
     * @template T of Model
     *
     * @param  T  $prototype
     * @return Builder<T>
     */
    public function resource(Model $prototype, string $driver, string $reference): Builder
    {
        return $prototype->newQuery()->useWritePdo()->where('driver', $driver)->where($this->referenceColumn($prototype), $reference);
    }

    public function retrieve(string $driver, Customer|Subscription|Transaction $prototype, string $reference): CustomerData|SubscriptionData|TransactionData
    {
        $instance = app(BillingManager::class)->driver($driver);
        $data = match (true) {
            $prototype instanceof Customer && $instance instanceof ManagesCustomers => $instance->retrieveCustomer(new CustomerReference($reference)),
            $prototype instanceof Subscription && $instance instanceof ManagesSubscriptions => $instance->retrieveSubscription(new SubscriptionReference($reference)),
            $prototype instanceof Transaction && $instance instanceof ManagesTransactions => $instance->retrieveTransaction(new TransactionReference($reference)),
            default => throw InvalidBillingPayload::because('The driver must provide a resource version or an authoritative lookup for this update.'),
        };
        $this->assertReference($reference, $data->reference->id);

        return $data;
    }

    public function assertReference(string $expected, string $actual): void
    {
        if ($expected !== $actual) {
            throw new BillingConflict('The provider returned a different resource reference.');
        }
    }

    public function version(Model $model): int
    {
        $version = $model->getAttribute('projection_version');

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * @template T of Customer|Subscription|Transaction
     *
     * @param  T  $prototype
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    public function write(Customer|Subscription|Transaction $prototype, string $driver, string $reference, Model $billable, array $attributes, ?int $providerVersion, ?int $observed = null): Customer|Subscription|Transaction
    {
        if ($providerVersion !== null && $providerVersion < 0) {
            throw InvalidBillingPayload::because('A provider resource version must be non-negative.');
        }
        $identity = ['billable_type' => $billable->getMorphClass(), 'billable_id' => $this->key($billable)];
        $query = $this->resource($prototype, $driver, $reference);
        try {
            return $prototype->getConnection()->transaction(function () use ($prototype, $query, $driver, $reference, $identity, $attributes, $providerVersion, $observed) {
                $model = (clone $query)->lockForUpdate()->first();
                if ($model !== null) {
                    $this->assertOwner($model, $identity);
                    $version = $this->version($model);
                    $current = $model->getAttribute('provider_version');
                    if ($providerVersion !== null && is_numeric($current)) {
                        if ($providerVersion <= (int) $current) {
                            return $model;
                        }
                    } elseif ($observed !== null && $version !== $observed) {
                        throw new ProjectionChanged('The billing projection changed while fetching the provider snapshot.');
                    }
                } else {
                    if ($observed !== null && $observed > 0) {
                        throw new BillingConflict('The billing resource disappeared while the provider request was in progress.');
                    }
                    $model = $prototype->newInstance($identity + ['driver' => $driver, $this->referenceColumn($prototype) => $reference]);
                    $version = 0;
                }

                $updates = array_diff_key($attributes, $identity + [
                    $model->getKeyName() => null,
                    'driver' => null,
                    $this->referenceColumn($model) => null,
                    'current_slot' => null,
                    'provider_version' => null,
                    'projection_version' => null,
                ]);
                if ($model instanceof Subscription && $model->exists) {
                    // The application assigns the subscription type. Many providers cannot echo it.
                    unset($updates['type']);
                }
                $this->assertRelatedOwner($model, $driver, $identity, $updates);
                $model->fill($updates);
                if ($model instanceof Subscription) {
                    $this->assignSubscriptionSlot($model, $identity);
                }
                $model->setAttribute('provider_version', $providerVersion);
                if (! $model->exists || $model->isDirty()) {
                    $model->setAttribute('projection_version', $version + 1);
                    $model->save();
                }

                return $model;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $winner = (clone $query)->first();
            if ($winner !== null && ! $prototype->getConnection()->transactionLevel()) {
                $this->assertOwner($winner, $identity);

                // A concurrent insert of this provider resource won. Apply against its current version.
                return $this->writeExisting($winner, $driver, $reference, $billable, $attributes, $providerVersion, $observed);
            }

            throw new BillingConflict('The provider resource conflicts with an existing billing slot or identity.', previous: $exception);
        }
    }

    public function deleteCustomer(Customer $model, int $observed): void
    {
        $model->newQuery()->whereKey($model->getKey())->where('projection_version', $observed)->delete();
    }

    /**
     * @template T of Customer|Subscription|Transaction
     *
     * @param  T  $winner
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    private function writeExisting(Customer|Subscription|Transaction $winner, string $driver, string $reference, Model $billable, array $attributes, ?int $providerVersion, ?int $observed): Customer|Subscription|Transaction
    {
        // Suppress re-entry into the insert-conflict recovery if another uniqueness constraint fails.
        return $winner->getConnection()->transaction(fn () => $this->write($winner, $driver, $reference, $billable, $attributes, $providerVersion, $observed));
    }

    /**
     * @param  array{billable_type: string, billable_id: string}  $identity
     */
    private function assertOwner(Model $model, array $identity): void
    {
        $owner = $model->getAttribute('billable_id');
        if ($model->getAttribute('billable_type') !== $identity['billable_type']
            || (! is_string($owner) && ! is_int($owner)) || (string) $owner !== $identity['billable_id']) {
            throw new BillingConflict('The provider reference is already bound to a different billable model.');
        }
    }

    /**
     * @param  array{billable_type: string, billable_id: string}  $identity
     * @param  array<string, mixed>  $attributes
     */
    private function assertRelatedOwner(Model $model, string $driver, array $identity, array $attributes): void
    {
        $reference = match (true) {
            $model instanceof Subscription => $attributes['provider_customer_id'] ?? null,
            $model instanceof Transaction => $attributes['provider_subscription_id'] ?? null,
            default => null,
        };
        if (is_string($reference)) {
            $parent = $this->prototype($model instanceof Subscription ? 'customer' : 'subscription');
            $related = $this->resource($parent, $driver, $reference)->first();
            if ($related !== null) {
                $this->assertOwner($related, $identity);
            }
        }
    }

    /**
     * @param  array{billable_type: string, billable_id: string}  $identity
     */
    private function assignSubscriptionSlot(Subscription $model, array $identity): void
    {
        if (! $model->occupiesSlot()) {
            $model->setAttribute('current_slot', null);

            return;
        }

        $slot = BillingCreation::slot(['subscription', $identity['billable_type'], $identity['billable_id'], $model->driver, $model->type]);
        $peers = $model->newQuery()->where($identity)->where('driver', $model->driver)->where('type', $model->type)
            ->where('provider_subscription_id', '<>', $model->provider_subscription_id)->lockForUpdate()->get();
        foreach ($peers as $peer) {
            if ($peer->occupiesSlot()) {
                throw new BillingConflict('There is already a current subscription for this billable, driver and type.');
            }
            if ($peer->getAttribute('current_slot') === $slot) {
                $peer->setAttribute('current_slot', null);
                $peer->save();
            }
        }
        $model->setAttribute('current_slot', $slot);
    }

    private function referenceColumn(Model $model): string
    {
        return match (true) {
            $model instanceof Customer => 'provider_customer_id',
            $model instanceof Subscription => 'provider_subscription_id',
            $model instanceof Transaction => 'provider_transaction_id',
            default => throw new InvalidArgumentException('Unknown billing resource model.'),
        };
    }

    private function key(Model $model): string
    {
        if (! $model->exists || (! is_int($model->getKey()) && ! is_string($model->getKey()))) {
            throw new InvalidArgumentException('The billable model must be persisted.');
        }

        return (string) $model->getKey();
    }
}

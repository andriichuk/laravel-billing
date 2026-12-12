<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Concerns;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\Builders\SubscriptionBuilder;
use Andriichuk\LaravelBilling\Contracts\BillingDriver;
use Andriichuk\LaravelBilling\Contracts\ManagesCustomers;
use Andriichuk\LaravelBilling\Data\CreateCustomerData;
use Andriichuk\LaravelBilling\Data\CustomerData;
use Andriichuk\LaravelBilling\Data\UpdateCustomerData;
use Andriichuk\LaravelBilling\Enums\Capability;
use Andriichuk\LaravelBilling\Exceptions\UnsupportedCapability;
use Andriichuk\LaravelBilling\Models\Customer;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Models\Transaction;
use Andriichuk\LaravelBilling\Support\BillingCreation;
use Andriichuk\LaravelBilling\Support\BillingModels;
use Andriichuk\LaravelBilling\Support\BillingSynchronizer;
use Andriichuk\LaravelBilling\ValueObjects\CustomerReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @mixin Model
 */
trait Billable
{
    public function billing(?string $driver = null): BillingDriver
    {
        return app(BillingManager::class)->driver($driver);
    }

    /**
     * @return MorphMany<Customer, $this>
     */
    public function billingCustomers(): MorphMany
    {
        return $this->morphMany(BillingModels::resolve('customer', Customer::class), 'billable');
    }

    public function billingCustomer(?string $driver = null): ?Customer
    {
        $driver ??= app(BillingManager::class)->defaultDriver();

        return $this->billingCustomers()->where('driver', $driver)->first();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $providerOptions
     */
    public function createBillingCustomer(?string $driver = null, ?string $name = null, ?string $email = null, array $metadata = [], array $providerOptions = [], ?string $idempotencyKey = null): Customer
    {
        $manager = app(BillingManager::class);
        $resolved = $manager->require(Capability::Customers, $driver);
        if (! $resolved instanceof ManagesCustomers) {
            throw UnsupportedCapability::for($resolved, Capability::Customers);
        }
        $key = $this->getKey();
        if (! $this->exists || (! is_int($key) && ! is_string($key))) {
            throw new \LogicException('The billable model must be persisted.');
        }
        $model = BillingModels::resolve('customer', Customer::class);
        $driverName = $resolved->name();
        $type = $this->getMorphClass();
        $key = (string) $key;

        return app(BillingCreation::class)->run(
            new $model,
            BillingCreation::slot(['customer', $type, $key, $driverName]),
            $idempotencyKey,
            [$name, $email, $metadata, $providerOptions],
            fn (): ?Customer => $this->billingCustomer($driverName),
            fn (string $operationKey): CustomerData => $resolved->createCustomer(new CreateCustomerData($type, $key, $name, $email, $metadata, $providerOptions, $operationKey)),
            fn (CustomerData $data): Customer => app(BillingSynchronizer::class)->customer($this, $driverName, $data),
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $providerOptions
     */
    public function syncBillingCustomer(?string $driver = null, ?string $name = null, ?string $email = null, array $metadata = [], array $providerOptions = []): Customer
    {
        $manager = app(BillingManager::class);
        $resolved = $manager->require(Capability::Customers, $driver);
        if (! $resolved instanceof ManagesCustomers) {
            throw UnsupportedCapability::for($resolved, Capability::Customers);
        }
        $customer = $this->billingCustomer($resolved->name());
        if ($customer === null) {
            return $this->createBillingCustomer($resolved->name(), $name, $email, $metadata, $providerOptions);
        }
        $sync = app(BillingSynchronizer::class);
        $version = $sync->version($customer);
        $result = $resolved->updateCustomer(new CustomerReference($customer->provider_customer_id), new UpdateCustomerData($name, $email, $metadata, $providerOptions));
        $sync->assertReference($customer->provider_customer_id, $result->reference->id);

        return $sync->projectAfterRequest($this, $resolved->name(), $result, $version);
    }

    /**
     * @return MorphMany<Subscription, $this>
     */
    public function subscriptions(): MorphMany
    {
        return $this->morphMany(BillingModels::resolve('subscription', Subscription::class), 'billable');
    }

    public function subscription(string $type = 'default', ?string $driver = null): ?Subscription
    {
        $driver ??= app(BillingManager::class)->defaultDriver();

        $history = $this->subscriptions()->where('driver', $driver)->where('type', $type)->latest('id');

        return (clone $history)->occupyingSlot()->first() ?? $history->first();
    }

    public function subscribed(string $type = 'default', ?string $price = null, ?string $driver = null): bool
    {
        $subscription = $this->subscription($type, $driver);

        return $subscription !== null && $subscription->valid() && ($price === null || $subscription->provider_price_id === $price);
    }

    public function newSubscription(string $type, string $price): SubscriptionBuilder
    {
        return new SubscriptionBuilder($this, $type, $price);
    }

    /**
     * @return MorphMany<Transaction, $this>
     */
    public function billingTransactions(): MorphMany
    {
        return $this->morphMany(BillingModels::resolve('transaction', Transaction::class), 'billable');
    }
}

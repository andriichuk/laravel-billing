<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Webhooks;

use Andriichuk\LaravelBilling\Data\Events\ChargebackOpened;
use Andriichuk\LaravelBilling\Data\Events\ChargebackUpdated;
use Andriichuk\LaravelBilling\Data\Events\CustomerCreated;
use Andriichuk\LaravelBilling\Data\Events\CustomerDeleted;
use Andriichuk\LaravelBilling\Data\Events\CustomerUpdated;
use Andriichuk\LaravelBilling\Data\Events\NormalizedEvent;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionCanceled;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionCreated;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionPaymentFailed;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionRenewalScheduled;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionUpdated as NormalizedSubscriptionUpdated;
use Andriichuk\LaravelBilling\Data\Events\TransactionFailed;
use Andriichuk\LaravelBilling\Data\Events\TransactionPending;
use Andriichuk\LaravelBilling\Data\Events\TransactionRefunded;
use Andriichuk\LaravelBilling\Data\Events\TransactionSucceeded;
use Andriichuk\LaravelBilling\Data\SubscriptionData;
use Andriichuk\LaravelBilling\Data\TransactionData;
use Andriichuk\LaravelBilling\Enums\SubscriptionStatus;
use Andriichuk\LaravelBilling\Events\SubscriptionUpdated;
use Andriichuk\LaravelBilling\Events\TransactionUpdated;
use Andriichuk\LaravelBilling\Exceptions\BillingResourceNotFound;
use Andriichuk\LaravelBilling\Models\Customer;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Models\Transaction;
use Andriichuk\LaravelBilling\Support\BillingSynchronizer;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;

final class WebhookHandlerRegistry
{
    /**
     * @var array<class-string<NormalizedEvent>, Closure(string, NormalizedEvent, ?string): void>
     */
    private array $customHandlers = [];

    public function __construct(private readonly BillingSynchronizer $synchronizer, private readonly Dispatcher $events) {}

    /**
     * @param  class-string<NormalizedEvent>  $eventClass  @param Closure(string, NormalizedEvent, ?string): void $handler
     */
    public function register(string $eventClass, Closure $handler): self
    {
        $this->customHandlers[$eventClass] = $handler;

        return $this;
    }

    public function apply(string $driver, NormalizedEvent $event): void
    {
        $notification = ($this->prepare($driver, $event))();
        if ($notification !== null) {
            $this->events->dispatch($notification);
        }
    }

    /**
     * Fetch any authoritative snapshot before the worker enters its checkpoint transaction.
     *
     * @return Closure(): (SubscriptionUpdated|TransactionUpdated|null)
     */
    public function prepare(string $driver, NormalizedEvent $event, ?string $deliveryKey = null): Closure
    {
        $custom = $this->customHandlers[$event::class] ?? null;
        if ($custom instanceof Closure) {
            return static function () use ($custom, $driver, $event, $deliveryKey): null {
                $custom($driver, $event, $deliveryKey);

                return null;
            };
        }

        $type = match (true) {
            $event instanceof CustomerCreated, $event instanceof CustomerUpdated, $event instanceof CustomerDeleted => 'customer',
            $event instanceof SubscriptionCreated, $event instanceof NormalizedSubscriptionUpdated, $event instanceof SubscriptionCanceled,
            $event instanceof SubscriptionPaymentFailed, $event instanceof SubscriptionRenewalScheduled => 'subscription',
            $event instanceof TransactionSucceeded, $event instanceof TransactionPending, $event instanceof TransactionFailed,
            $event instanceof TransactionRefunded, $event instanceof ChargebackOpened, $event instanceof ChargebackUpdated => 'transaction',
            default => null,
        };
        if ($type === null) {
            return static fn (): null => null;
        }

        $prototype = $this->synchronizer->prototype($type);
        $reference = $event->providerResourceId();
        $current = $this->synchronizer->resource($prototype, $driver, $reference)->first();
        $observed = $current === null ? 0 : $this->synchronizer->version($current);
        $version = $event->providerVersion;
        $knownVersion = $current?->getAttribute('provider_version');
        if ($version !== null && is_numeric($knownVersion) && $version <= (int) $knownVersion) {
            return static fn (): null => null;
        }

        if ($event instanceof CustomerDeleted || $version === null || ($current !== null && $knownVersion === null)
            || ($prototype instanceof Customer && $current === null)) {
            try {
                $data = $this->synchronizer->retrieve($driver, $prototype, $reference);
            } catch (BillingResourceNotFound $exception) {
                if (! $event instanceof CustomerDeleted) {
                    throw $exception;
                }

                return function () use ($current, $observed): null {
                    if ($current instanceof Customer) {
                        $this->synchronizer->deleteCustomer($current, $observed);
                    }

                    return null;
                };
            }

            $billable = $this->billable($driver, $event, $current, $data instanceof SubscriptionData ? $data->customerId : null, $data instanceof TransactionData ? $data->subscriptionId : null);

            return fn () => $this->notification($this->synchronizer->project($billable, $driver, $data, $observed, notify: false), $event);
        }

        $attributes = $this->attributes($prototype, $event);
        $billable = $this->billable(
            $driver, $event, $current,
            $attributes['provider_customer_id'] ?? null,
            $attributes['provider_subscription_id'] ?? null,
        );
        if ($current === null && $prototype instanceof Subscription) {
            $attributes += ['type' => 'default', 'status' => SubscriptionStatus::Unknown, 'quantity' => 1, 'auto_renew' => true];
        }

        return fn () => $this->notification($this->synchronizer->write($prototype, $driver, $reference, $billable, $attributes, $version, $observed), $event);
    }

    private function notification(Customer|Subscription|Transaction $model, NormalizedEvent $event): SubscriptionUpdated|TransactionUpdated|null
    {
        if (! $this->synchronizer->hasProjectionChanges($model)) {
            return null;
        }

        return match (true) {
            $model instanceof Subscription => new SubscriptionUpdated($model, $event),
            $model instanceof Transaction => new TransactionUpdated($model, $event),
            default => null,
        };
    }

    private function billable(string $driver, NormalizedEvent $event, ?Model $current, mixed $customerId, mixed $subscriptionId): Model
    {
        $data = $event->data();
        if ($current === null && ! isset($data['billable_type'], $data['billable_id'])) {
            $current = $this->synchronizer->relatedOwner($driver, $customerId, $subscriptionId);
        }

        return $this->synchronizer->billable(
            $data['billable_type'] ?? $current?->getAttribute('billable_type'),
            $data['billable_id'] ?? $current?->getAttribute('billable_id'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Customer|Subscription|Transaction $prototype, NormalizedEvent $event): array
    {
        $columns = match (true) {
            $prototype instanceof Customer => ['name', 'email', 'trial_ends_at', 'provider_data', 'metadata'],
            $prototype instanceof Subscription => ['type', 'provider_customer_id', 'provider_product_id', 'provider_price_id', 'status', 'quantity', 'currency', 'recurring_amount', 'billing_interval', 'billing_interval_count', 'auto_renew', 'trial_ends_at', 'next_charge_at', 'ends_at', 'paused_at', 'provider_data', 'metadata'],
            $prototype instanceof Transaction => ['provider_subscription_id', 'type', 'status', 'amount', 'currency', 'billed_at', 'provider_data', 'metadata'],
        };
        $attributes = array_intersect_key($event->data(), array_flip($columns));
        if ($prototype instanceof Transaction) {
            $attributes['status'] ??= match (true) {
                $event instanceof TransactionSucceeded => 'succeeded',
                $event instanceof TransactionPending => 'pending',
                $event instanceof TransactionFailed => 'failed',
                $event instanceof TransactionRefunded => 'refunded',
                $event instanceof ChargebackOpened, $event instanceof ChargebackUpdated => 'disputed',
                default => 'unknown',
            };
        } elseif ($event instanceof SubscriptionCanceled) {
            $attributes['status'] ??= SubscriptionStatus::Canceled;
        } elseif ($event instanceof SubscriptionPaymentFailed) {
            $attributes['status'] ??= SubscriptionStatus::PastDue;
        }

        return $attributes;
    }
}

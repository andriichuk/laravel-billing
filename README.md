# Laravel Billing

A vendor-agnostic subscription billing core for Laravel 13 and PHP 8.5. It provides a Cashier-like application API while keeping Stripe, Paddle, BlueSnap, and every other provider in separate driver packages.

> **Stability:** This package is pre-1.0. Its contracts are intentionally being validated against the first external BlueSnap driver before a stable release. The current development release is available on [Packagist](https://packagist.org/packages/andriichuk/laravel-billing).

## Architecture

The payment provider is authoritative. Laravel Billing stores a normalized local projection for application queries, authorization, UI, reporting, webhook recovery, and reconciliation. The core knows stable billing concepts only and has no provider SDK dependency.

Drivers expose small capability contracts instead of one mandatory mega-interface. Every stored customer, subscription, transaction, and webhook includes its driver name, so one billable model can use several providers simultaneously. Provider responses retain sanitized raw data, command DTOs accept `providerOptions`, and `Billing::driver()` provides an intentional escape hatch to a driver.

See [docs/architecture.md](docs/architecture.md) for the full design.

## Requirements and installation

- PHP 8.5+
- Laravel 13
- A configured queue worker for production webhooks

Install the current development release from Packagist:

```bash
composer require andriichuk/laravel-billing:dev-main
```

Laravel package discovery registers the service provider. Publish configuration and migrations, then migrate:

```bash
php artisan vendor:publish --tag=billing-config
php artisan vendor:publish --tag=billing-migrations
php artisan migrate
```

The published configuration selects a default driver, driver-specific settings, replaceable model classes, webhook queue routing, and retention. Set `BILLING_DRIVER` before using the default-driver API.

### Upgrading an existing installation

Pause billing writes and workers during the schema upgrade. Publish and run the new billing migrations, and rebuild the application's configuration and route caches. If the application already has a published `billing.php`, explicitly set `billing.webhooks.enabled` and populate `billing.webhooks.drivers` before restoring live webhook traffic.

Provider date columns now use UTC. Reconcile existing records with the provider if the previous installation stored non-UTC wall times or imported deadlines with offsets. The subscription migration keeps historical rows when a new purchase reuses a type.

## Billable models

Add the trait to an Eloquent model:

```php
use Andriichuk\LaravelBilling\Concerns\Billable;

class User extends Authenticatable
{
    use Billable;
}
```

The local query API is driver-aware:

```php
$user->billingCustomer();
$user->billingCustomer('stripe');

$user->subscriptions()->latest()->get();
$user->subscription('default', driver: 'bluesnap');
$user->subscribed('default', price: 'price-123', driver: 'stripe');
```

## Installing and selecting drivers

Provider packages register themselves with Laravel's extension mechanism:

```php
use Andriichuk\LaravelBilling\Billing;

Billing::extend('acme', function ($app, array $config) {
    return new AcmeBillingDriver(/* provider dependencies */);
});
```

Set `BILLING_DRIVER=acme` for the default, or choose explicitly:

```php
$driver = Billing::driver();
$acme = Billing::driver('acme');
$same = $user->billing('acme');
```

## Customers

Creating or synchronizing a customer calls the selected provider and updates the local projection:

```php
$customer = $user->createBillingCustomer(
    driver: 'acme',
    name: $user->name,
    email: $user->email,
    metadata: ['account_tier' => 'pro'],
    providerOptions: ['locale' => 'en'],
);

$customer = $user->syncBillingCustomer('acme', name: 'Updated Name');
```

## Subscriptions

The builder validates common input, creates typed command data, and delegates remote work to `ManagesSubscriptions`.

```php
$subscription = $user->newSubscription('default', 'price-123')
    ->driver('acme')
    ->quantity(5)
    ->trialDays(14)
    ->paymentMethod('pm-opaque-reference')
    ->withMetadata(['team' => 'platform'])
    ->withProviderOptions(['provider_specific_key' => 'value'])
    ->idempotencyKey($purchaseIntentId)
    ->create();
```

A create reserves its billing slot before making the provider request. Retry an uncertain create with the same arguments and idempotency key to recover the provider result. Use a new key for a new purchase after the earlier subscription ends. Call the create API after any enclosing billing database transaction commits. Repeated customer creation returns the existing customer mapping.

Money uses validated decimal strings and uppercase ISO 4217 codes. Floats are intentionally not accepted. Cancellation drivers receive an explicit `CancellationMode::AtPeriodEnd` or `CancellationMode::Immediately`; pause, proration, quantity changes, and plan changes are separate optional capabilities.

Normalized subscription states are `active`, `trialing`, `past_due`, `paused`, `canceled`, `finished`, `incomplete`, and `unknown`. Local models expose `active()`, `onTrial()`, `onGracePeriod()`, `recurring()`, and `valid()` helpers without claiming that every provider has identical lifecycle behavior.

## Capability checks

```php
use Andriichuk\LaravelBilling\Enums\Capability;

if (Billing::driver('acme')->supports(Capability::Refunds)) {
    // Resolve the driver and use its SupportsRefunds contract.
}
```

Core orchestration throws `UnsupportedCapability` with the driver and capability names when an unavailable operation is attempted.

## Webhooks and queues

Explicitly enabling webhook ingress registers the delivery endpoint.

```text
POST /billing/webhooks/{driver}
```

The driver verifies the exact raw body before anything is persisted. The driver supplies sanitized data before the event is stored idempotently in `billing_webhook_events`. The ledger is the durable source for queue handoff and recovery. Workers atomically claim deliveries and checkpoint each completed item. Unknown valid events remain available with `ignored` status and dispatch `WebhookIgnored`.

Configure a durable queue and run both the worker and Laravel scheduler in production.

```dotenv
QUEUE_CONNECTION=redis
BILLING_DRIVER=acme
BILLING_WEBHOOKS_ENABLED=true
BILLING_WEBHOOK_DRIVERS=acme
```

```bash
php artisan queue:work --queue=billing,default
php artisan billing:webhooks:retry --driver=acme
php artisan billing:webhooks:prune --dry-run
php artisan billing:webhooks:prune --days=90 --force
```

See [docs/webhooks.md](docs/webhooks.md) before exposing a provider endpoint.

## Reconciliation

Reconciliation refreshes the local projection from authoritative provider data:

```bash
php artisan billing:reconcile
php artisan billing:reconcile --driver=acme
php artisan billing:reconcile --model=subscription
php artisan billing:reconcile --model=subscription --id=123
php artisan billing:reconcile --driver=acme --dry-run
php artisan billing:reconcile --driver=acme --cursor=123 --page-size=250
php artisan billing:reconcile --driver=acme --since="2026-09-01T00:00:00Z"
php artisan billing:reconcile --model=subscription --id=123 --force
```

Drivers implement `ReconcilesResources` and stream normalized provider resources. IDs match exact provider resource identifiers. A model without an ID requests a sweep; a model and ID request one resource. `since` is provider-dependent, while `cursor` and `pageSize` let scheduled jobs resume bounded pages.

The core resolves a resource's billable from the matching local provider-ID row. For a provider resource that has never been seen locally, bind `ResolvesReconciliationBillables` in the application and map provider data to a persisted model:

```php
use Andriichuk\LaravelBilling\Contracts\ResolvesReconciliationBillables;

$this->app->bind(ResolvesReconciliationBillables::class, AccountBillingResolver::class);
```

The resolver receives the driver name, model kind, and resource DTO. For unseen subscriptions and transactions, the core also checks established customer and subscription mappings. Return `null` when the resolver cannot identify the owner; reconciliation reports and skips that orphan without failing the sweep.

Subscription and transaction lifecycle events are emitted through the same synchronizer used by webhook projections. They include the persisted billing model and provider resource identity, so listeners can re-read authoritative state under their own lock. Events are dispatched only when projection attributes changed; `--force` explicitly replays them. `--dry-run` performs the same comparison but writes and dispatches nothing.

## Events

Laravel lifecycle events are independent of provider event names:

- `WebhookReceived`, `WebhookProcessed`, `WebhookIgnored`, `WebhookFailed`
- `SubscriptionUpdated`
- `TransactionUpdated`

Drivers may normalize customer, subscription, transaction, renewal, payment-failure, refund, and chargeback events. Applications can listen to lifecycle events without depending on provider payload formats.

## Provider escape hatches

- DTO results expose `rawProviderData()` containing sanitized provider data.
- Customer and subscription commands accept `providerOptions`.
- `Billing::driver('name')` returns the underlying driver for provider-only APIs.
- Payment methods are opaque `PaymentMethodReference` values; the core never normalizes or stores raw card, bank, or wallet payloads.

## Security

Drivers must remove authorization headers, signature secrets, PANs, CVVs, and sensitive payment data before returning provider data or parsed webhook payloads. Never log raw credentials or payment instruments. Verify webhook signatures against the untouched request bytes, use HTTPS, isolate provider secrets in environment-backed configuration, and use a durable non-sync queue in production.

## Development

```bash
composer install
composer format
composer format:test
composer test
composer analyse
composer check
composer validate --strict
```

The bundled fake driver records requests in memory, simulates failures, honors create idempotency keys, and enables full lifecycle tests without network calls. Applications can opt into it in local and testing environments through `billing.drivers.fake.enabled` and an explicit `billing.drivers.fake.secret`. External drivers can extend `DriverComplianceTestCase`; see [docs/driver-authoring.md](docs/driver-authoring.md).

## License

MIT. See [LICENSE.md](LICENSE.md).

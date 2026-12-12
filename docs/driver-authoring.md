# Driver authoring

## Registration

A provider package should register a named driver from its service provider:

```php
Billing::extend('acme', function (Application $app, array $config): AcmeDriver {
    return new AcmeDriver(
        client: $app->make(AcmeClient::class),
        webhookSecret: (string) $config['webhook_secret'],
    );
});
```

Keep SDK packages and credentials in the driver package. The core package must remain installable without them.

## Required and optional contracts

Every driver implements `BillingDriver`: a stable name, a unique list of `Capability` cases, and `supports()`. Implement only applicable operation contracts:

- `ManagesCustomers`
- `ManagesSubscriptions`
- `ManagesTransactions`
- `ProcessesWebhooks`
- `ReconcilesResources`
- optional `Supports*` contracts for trials, plan/quantity changes, proration, pause/resume, checkout, refunds, invoices, usage, and payment-method updates

Capability reporting and implemented contracts must agree. Never advertise behavior that silently degrades. The core throws `UnsupportedCapability`; drivers should do the same for conditional restrictions discovered at runtime.

## DTO mapping

Accept core command DTOs and map them to the provider SDK at the edge. Return normalized result DTOs after a confirmed provider response. Use decimal strings for money. Keep provider payment methods opaque. Store the provider's original normalized status and useful non-sensitive fields in `rawProviderData()`, while mapping an honest core status (including `unknown` when needed).

Treat `providerOptions` as an explicit escape hatch. Validate supported keys and pass them only to the intended provider call. Do not mutate the input DTO.

## Exception translation

Catch SDK exceptions at the driver boundary and translate them:

- malformed application data → `InvalidBillingPayload`
- general remote failure → `ProviderRequestFailed`
- timeouts, rate limits, and temporary outages → `RetryableProviderOperation`
- confirmed payment refusal → `PaymentDeclined`
- absent remote object → `BillingResourceNotFound`
- concurrency/idempotency conflict → `BillingConflict`

Preserve the original throwable as the exception previous value when it is safe and useful. Never expose credentials or raw payment data in messages.

## Webhook verification and normalization

`verifyWebhook(WebhookRequest)` receives the exact raw body, normalized multi-value headers, source IP, method, and receipt time. Verify signatures before parsing or persistence. Throw `InvalidWebhookSignature` on failure.

`parseWebhook()` returns a stable provider event key, provider event type, optional resource identifier, sanitized payload, and zero or more normalized events. Use the same event key for every redelivery within a driver. The ledger deduplicates keys while their rows are retained. Unknown valid events should return zero normalized events; the core stores and marks them ignored.

Map provider payloads to the typed normalized events in `Data\Events`. Match established resources by driver and provider reference. For new resources, include `billable_type` and `billable_id` or a provider customer or subscription reference that identifies an established owner. Attribute names must match the normalized database projection.

When the provider supplies a monotonic per-resource revision, pass it as `providerVersion` on both events and resource DTOs. Use the same ordering for a resource in both paths. If the version is unavailable, leave it unset and implement the corresponding authoritative retrieval method. The core can perform that lookup when processing webhooks. A provider dashboard GET check can use `HandlesWebhookProbes`.

## Sanitization

Before returning provider data or webhook payloads, recursively remove:

- authorization headers and bearer/basic credentials
- API keys, webhook secrets, and signature secrets
- PANs, CVVs/CVCs, magnetic-stripe or cryptogram data
- unredacted bank-account or identity data
- provider fields that the application does not need

Prefer an allowlist over a denylist. Sanitization is a driver responsibility because only the driver understands its payload.

## Idempotency and concurrency

Forward the create DTO's idempotency key to the provider. The core persists and reuses the same outbound key when a create result is uncertain. Drivers whose provider cannot safely replay a create must recover by operation reference or reject the retry before submitting a second purchase. Translate a failure as `PaymentDeclined` or `InvalidBillingPayload` only when the provider definitively rejected the create.

Use sanitized payloads and deterministic normalization for webhook redelivery.

Reconciliation must stream authoritative normalized resources without directly mutating core tables or resolving application models. A request with a model and ID is targeted. A model without an ID, or an empty request, is a sweep. IDs are exact provider resource IDs. Honor the request cursor and page size and use a provider-side `since` filter when one exists.

Return the model kind and normalized resource DTO in each `ReconciliationResult`. The core preserves established billable ownership and subscription types. For unseen resources, the core checks related provider-ID rows and calls the application's `ResolvesReconciliationBillables` implementation if needed. Unresolved resources are skipped.

## Compliance tests

Extend `Andriichuk\LaravelBilling\Testing\DriverComplianceTestCase`, then add capability-specific tests covering:

- identity and capability consistency
- complete customer and subscription lifecycles
- cancellation modes and optional capability behavior
- decimal money and provider option forwarding
- exception translation and retryability
- exact raw-body signature verification
- deterministic event keys and normalized mappings
- sanitization of sensitive fixtures
- idempotent creates and webhook redelivery
- reconciliation results

No compliance test should make an uncontrolled real network call. Use SDK fakes, mock transports, or recorded sanitized fixtures.

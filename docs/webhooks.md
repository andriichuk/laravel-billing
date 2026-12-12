# Webhooks

## Request pipeline

The application enables `POST /billing/webhooks/{driver}` and explicitly lists enabled drivers in `billing.webhooks.drivers`. The controller preserves the original request bytes. The driver authenticates those bytes before parsing or persistence. Invalid signatures return HTTP 400. A driver may implement `HandlesWebhookProbes` for its provider's read-only GET configuration check.

The unique `(driver, event_key)` ledger row is the durable queue handoff. Provider redelivery can recover a failed handoff. Laravel's scheduler automatically retries pending and stale handoffs every minute while ingress is enabled. A failed processing attempt is eligible for automatic Laravel retries when the error is retryable, and for operator-driven recovery through the ledger.

A dispatch token identifies the current handoff. Workers claim the row atomically, then checkpoint each completed event. Built-in projection writes and the checkpoint share a database transaction when the models use the ledger's connection. Projection lifecycle events dispatch after commit. Custom handlers receive an optional third argument with a stable delivery key. Use it for idempotency when a handler writes externally or on a separate connection.

A versioned event can update the projection only when its provider revision is newer. When versions cannot establish the order, the worker retrieves the current provider resource. Unknown valid events are stored with ignored status.

## Production configuration

Enable only the active provider profiles and use a durable queue. Configure `billing.webhooks.connection` and `billing.webhooks.queue` to isolate billing work. Run a worker for that connection and queue and run Laravel's scheduler. On installations with published configuration, set `enabled` and `drivers` in the published file before caching routes. Keep the endpoint outside browser CSRF middleware.

Inspect processing failures with the ledger and the application's `WebhookFailed` listener. The ledger records the exception class so raw provider or database error text stays out of the stored error field. Recover failed or stuck rows with the retry command. Its `--pending` option restricts recovery to unfinished handoffs and stale jobs.

```bash
php artisan billing:webhooks:retry --dry-run
php artisan billing:webhooks:retry --driver=acme --limit=100
```

Pruning has a non-destructive preview and confirmation by default:

```bash
php artisan billing:webhooks:prune --dry-run
php artisan billing:webhooks:prune --days=90
php artisan billing:webhooks:prune --days=90 --force
```

Only processed and ignored rows are pruned. Failed or in-flight evidence is retained.

## Security checklist

- Verify signatures against the exact raw body before decoding.
- Use constant-time signature comparison where relevant.
- Support provider timestamp/replay protections.
- Sanitize before returning `ParsedWebhook`.
- Never include signature secrets, authorization headers, PANs, CVVs, or raw payment instruments.
- Use HTTPS and rotate webhook secrets according to provider procedures.
- Treat payload data as untrusted even after signature verification.
- Keep handlers idempotent and expect duplicates, delays, and out-of-order delivery.

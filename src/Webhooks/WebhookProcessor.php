<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Webhooks;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\Contracts\ProcessesWebhooks;
use Andriichuk\LaravelBilling\Data\Events\NormalizedEvent;
use Andriichuk\LaravelBilling\Data\Events\NormalizedEventData;
use Andriichuk\LaravelBilling\Data\WebhookRequest;
use Andriichuk\LaravelBilling\Enums\Capability;
use Andriichuk\LaravelBilling\Enums\WebhookStatus;
use Andriichuk\LaravelBilling\Events\WebhookFailed;
use Andriichuk\LaravelBilling\Events\WebhookIgnored;
use Andriichuk\LaravelBilling\Events\WebhookProcessed;
use Andriichuk\LaravelBilling\Events\WebhookReceived;
use Andriichuk\LaravelBilling\Exceptions\RetryableProviderOperation;
use Andriichuk\LaravelBilling\Exceptions\UnsupportedCapability;
use Andriichuk\LaravelBilling\Jobs\ProcessWebhook;
use Andriichuk\LaravelBilling\Models\WebhookEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

final class WebhookProcessor
{
    public function __construct(private readonly BillingManager $billing, private readonly WebhookHandlerRegistry $handlers, private readonly Dispatcher $events) {}

    public function receive(string $driverName, WebhookRequest $request): WebhookEvent
    {
        $driver = $this->billing->require(Capability::Webhooks, $driverName);
        if (! $driver instanceof ProcessesWebhooks) {
            throw UnsupportedCapability::for($driver, Capability::Webhooks);
        }
        $driver->verifyWebhook($request);
        $parsed = $driver->parseWebhook($request);
        $normalized = array_map(static fn (NormalizedEvent $event): array => [
            'class' => $event::class,
            'resource_id' => $event->providerResourceId(),
            'provider_version' => $event instanceof NormalizedEventData ? $event->providerVersion : null,
            'data' => $event->data(),
        ], $parsed->events);

        $webhook = WebhookEvent::configuredQuery()->createOrFirst(
            ['driver' => $driverName, 'event_key' => $parsed->eventKey],
            [
                'event_type' => $parsed->eventType,
                'provider_resource_id' => $parsed->providerResourceId,
                'status' => WebhookStatus::Received,
                'payload' => ['provider' => $parsed->sanitizedPayload, 'normalized' => $normalized],
                'received_at' => $request->receivedAt,
            ],
        );
        if ($webhook->wasRecentlyCreated) {
            $this->notify($webhook, new WebhookReceived($webhook));
        }
        $this->enqueue($webhook);

        return $webhook->refresh();
    }

    /**
     * @return Builder<WebhookEvent>
     */
    public function pending(bool $includeFailed = false): Builder
    {
        $configured = config('billing.webhooks.stuck_after_minutes', 15);
        $minutes = is_numeric($configured) ? max(1, (int) $configured) : 15;
        $stale = now()->subMinutes($minutes);
        $immediate = $includeFailed ? [WebhookStatus::Received, WebhookStatus::Failed] : [WebhookStatus::Received];

        return WebhookEvent::configuredQuery()->whereIn('driver', $this->billing->registeredDrivers())->where(function (Builder $query) use ($immediate, $stale): void {
            $query->whereIn('status', $immediate)->orWhere(function (Builder $query) use ($stale): void {
                $query->whereIn('status', [WebhookStatus::Queued, WebhookStatus::Processing])->where('updated_at', '<=', $stale);
            });
        });
    }

    public function enqueue(WebhookEvent $webhook, bool $includeFailed = false): bool
    {
        $key = $webhook->getKey();
        if (! is_int($key) && ! is_string($key)) {
            throw new UnexpectedValueException('Persisted webhook has no scalar key.');
        }
        $token = (string) Str::uuid();
        $updated = $this->pending($includeFailed)->whereKey($key)->update([
            'status' => WebhookStatus::Queued->value,
            'dispatch_token' => $token,
            'processing_token' => null,
            'queued_at' => now(),
            'failed_at' => null,
            'error' => null,
        ]);
        if ($updated !== 1) {
            return false;
        }

        $job = new ProcessWebhook($key, $token);
        $connection = config('billing.webhooks.connection');
        $queue = config('billing.webhooks.queue');
        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }
        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }

        $dispatch = function () use ($webhook, $key, $token, $job): void {
            try {
                Bus::dispatch($job);
            } catch (Throwable $exception) {
                // A sync worker or a fast async worker may already own the row.
                $webhook->newQuery()->whereKey($key)->where('dispatch_token', $token)->where('status', WebhookStatus::Queued)
                    ->update(['status' => WebhookStatus::Received->value, 'error' => 'Queue handoff failed.', 'queued_at' => null, 'dispatch_token' => null]);
                throw $exception;
            }
        };
        $database = $webhook->getConnection();
        if ($database->transactionLevel() > 0) {
            $database->afterCommit($dispatch);
        } else {
            $dispatch();
        }

        return true;
    }

    public function process(WebhookEvent $webhook, ?string $dispatchToken = null): void
    {
        if (! in_array($webhook->driver, $this->billing->registeredDrivers(), true)) {
            return;
        }

        $key = $webhook->getKey();
        $token = (string) Str::uuid();
        $base = $webhook->newQuery()->whereKey($key);
        $claimed = (clone $base)->where('dispatch_token', $dispatchToken)
            ->whereIn('status', [WebhookStatus::Queued, WebhookStatus::Failed])
            ->increment('attempts', 1, [
                'status' => WebhookStatus::Processing->value,
                'processing_token' => $token,
                'error' => null,
            ]);
        if ($claimed !== 1) {
            return;
        }

        $owned = (clone $base)->where('status', WebhookStatus::Processing)->where('processing_token', $token);
        $database = $webhook->getConnection();

        try {
            $webhook->refresh();
            $items = $webhook->payload['normalized'] ?? [];
            if (! is_array($items) || ! array_is_list($items)) {
                throw new UnexpectedValueException('Stored webhook has an invalid normalized event list.');
            }
            for ($index = $webhook->next_event_index; $index < count($items); $index++) {
                $event = $this->restoreEvent($items[$index]);
                $deliveryKey = hash('sha256', serialize([$webhook->driver, $webhook->event_key, $index]));
                $apply = $this->handlers->prepare($webhook->driver, $event, $deliveryKey);
                $continued = $database->transaction(function () use ($owned, $index, $apply, $webhook): bool {
                    $ledger = (clone $owned)->lockForUpdate()->first();
                    if ($ledger === null || $ledger->next_event_index !== $index) {
                        return false;
                    }
                    $notification = $apply();
                    $ledger->forceFill(['next_event_index' => $index + 1])->save();
                    if ($notification !== null) {
                        $this->notify($webhook, $notification);
                    }

                    return true;
                }, 3);
                if (! $continued) {
                    return;
                }
            }
            $status = $items === [] ? WebhookStatus::Ignored : WebhookStatus::Processed;
            if ((clone $owned)->update(['status' => $status->value, 'processed_at' => now(), 'failed_at' => null, 'processing_token' => null]) === 1) {
                $webhook->refresh();
                $this->notify($webhook, $status === WebhookStatus::Ignored ? new WebhookIgnored($webhook) : new WebhookProcessed($webhook));
            }
        } catch (Throwable $exception) {
            if ((clone $owned)->update([
                'status' => WebhookStatus::Failed->value,
                'failed_at' => now(),
                'error' => $exception::class,
                'processing_token' => null,
            ]) === 1) {
                $webhook->refresh();
                $this->notify($webhook, new WebhookFailed($webhook, $exception));
            }
            if ($exception instanceof RetryableProviderOperation) {
                throw $exception;
            }
        }
    }

    private function notify(WebhookEvent $webhook, object $notification): void
    {
        $listener = function () use ($notification): void {
            try {
                $this->events->dispatch($notification);
            } catch (Throwable $exception) {
                report($exception);
            }
        };
        $database = $webhook->getConnection();
        if ($database->transactionLevel() > 0) {
            $database->afterCommit($listener);
        } else {
            $listener();
        }
    }

    private function restoreEvent(mixed $item): NormalizedEvent
    {
        if (! is_array($item)) {
            throw new UnexpectedValueException('Stored normalized webhook event is invalid.');
        }
        $class = $item['class'] ?? null;
        $id = $item['resource_id'] ?? null;
        $data = $item['data'] ?? [];
        $version = $item['provider_version'] ?? null;
        if (! is_string($class) || ! str_starts_with($class, 'Andriichuk\\LaravelBilling\\Data\\Events\\')
            || ! is_subclass_of($class, NormalizedEventData::class) || ! is_string($id) || ! is_array($data)
            || ($version !== null && (! is_int($version) || $version < 0))) {
            throw new UnexpectedValueException('Stored normalized webhook event is invalid.');
        }

        /** @var array<string, mixed> $data */
        return new $class($id, $data, $version);
    }
}

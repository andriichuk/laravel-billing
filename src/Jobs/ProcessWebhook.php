<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Jobs;

use Andriichuk\LaravelBilling\Models\WebhookEvent;
use Andriichuk\LaravelBilling\Webhooks\WebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ProcessWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int|string $webhookId, public readonly ?string $dispatchToken = null) {}

    public function handle(WebhookProcessor $processor): void
    {
        $event = WebhookEvent::configuredQuery()->find($this->webhookId);
        if ($event !== null) {
            $processor->process($event, $this->dispatchToken ?? null);
        }
    }
}

<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Console;

use Andriichuk\LaravelBilling\Webhooks\WebhookProcessor;
use Illuminate\Console\Command;
use Throwable;

final class RetryWebhooksCommand extends Command
{
    protected $signature = 'billing:webhooks:retry {--driver=} {--pending : Recover stranded jobs without retrying processing failures} {--dry-run} {--limit=100}';

    protected $description = 'Requeue failed or stuck billing webhooks';

    public function handle(WebhookProcessor $processor): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! is_int($limit) || $limit < 1 || $limit > 10000) {
            $this->components->error('Limit must be between 1 and 10000.');

            return self::INVALID;
        }
        $includeFailed = ! $this->option('pending');
        $query = $processor->pending($includeFailed);
        $driver = $this->option('driver');
        if (is_string($driver) && $driver !== '') {
            $query->where('driver', $driver);
        }
        $events = $query->oldest($query->getModel()->getKeyName())->limit($limit)->get();
        $failed = false;
        $dryRun = (bool) $this->option('dry-run');
        foreach ($events as $event) {
            try {
                if ($dryRun || $processor->enqueue($event, $includeFailed)) {
                    $this->line(($dryRun ? 'Would retry ' : 'Retried ').$event->driver.':'.$event->event_key);
                }
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error('Webhook dispatch failed for '.$event->driver.':'.$event->event_key);
                $failed = true;
            }
        }
        $this->components->info($events->count().' webhook(s) selected.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

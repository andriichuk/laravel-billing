<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Tests;

use Andriichuk\LaravelBilling\Billing;
use Andriichuk\LaravelBilling\Data\Events\NormalizedEvent;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionCanceled;
use Andriichuk\LaravelBilling\Data\Events\SubscriptionUpdated;
use Andriichuk\LaravelBilling\Data\SubscriptionData;
use Andriichuk\LaravelBilling\Enums\CancellationMode;
use Andriichuk\LaravelBilling\Enums\SubscriptionStatus;
use Andriichuk\LaravelBilling\Enums\WebhookStatus;
use Andriichuk\LaravelBilling\Exceptions\RetryableProviderOperation;
use Andriichuk\LaravelBilling\Models\WebhookEvent;
use Andriichuk\LaravelBilling\Support\BillingSynchronizer;
use Andriichuk\LaravelBilling\Testing\FakeDriver;
use Andriichuk\LaravelBilling\Tests\Fixtures\User;
use Andriichuk\LaravelBilling\ValueObjects\SubscriptionReference;
use Andriichuk\LaravelBilling\Webhooks\WebhookHandlerRegistry;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

final class WebhookRecoveryTest extends TestCase
{
    #[Test]
    public function ingress_requires_allowlisting_the_driver(): void
    {
        config()->set('billing.webhooks.drivers', []);
        $this->deliver('allowlist')->assertNotFound();
        self::assertDatabaseCount('billing_webhook_events', 0);
    }

    #[Test]
    public function redelivery_recovers_a_failed_queue_handoff(): void
    {
        config()->set('billing.webhooks.connection', 'missing-connection');
        $this->deliver('handoff')->assertServerError();
        $row = WebhookEvent::query()->sole();
        self::assertSame(WebhookStatus::Received, $row->status);

        config()->set('billing.webhooks.connection', 'sync');
        $this->deliver('handoff')->assertNoContent();
        $this->deliver('handoff')->assertNoContent();
        $row->refresh();
        self::assertSame(WebhookStatus::Ignored, $row->status);
        self::assertSame(1, $row->attempts);
    }

    #[Test]
    public function retrying_uses_the_configured_model_and_preserves_the_worker_terminal_state(): void
    {
        Schema::rename('billing_webhook_events', 'custom_webhook_events');
        config()->set('billing.models.webhook_event', CustomWebhookEvent::class);
        try {
            $this->deliver('method')->assertNoContent();
            $row = CustomWebhookEvent::query()->sole();
            self::assertSame(WebhookStatus::Ignored, $row->status);
            $row->update(['status' => WebhookStatus::Failed]);
            $this->artisanCommand('billing:webhooks:retry')->assertSuccessful();
            $row->refresh();
            self::assertSame(WebhookStatus::Ignored, $row->status);
            self::assertSame(2, $row->attempts);
            $row->update(['processed_at' => now()->subDays(100)]);
            $this->artisanCommand('billing:webhooks:prune', ['--force' => true])->assertSuccessful();
            self::assertDatabaseCount('custom_webhook_events', 0);
        } finally {
            Schema::rename('custom_webhook_events', 'billing_webhook_events');
        }
    }

    #[Test]
    public function an_envelope_resumes_at_the_failed_item(): void
    {
        $seen = [];
        app(WebhookHandlerRegistry::class)->register(SubscriptionUpdated::class, function (string $driver, NormalizedEvent $event, ?string $key) use (&$seen): void {
            $seen[] = [$event->providerResourceId(), $key];
            if (count($seen) === 2) {
                throw new RetryableProviderOperation('Temporary test failure.');
            }
        });
        $row = WebhookEvent::query()->create([
            'driver' => 'fake', 'event_key' => 'multi', 'event_type' => 'subscription.updated', 'status' => WebhookStatus::Failed, 'received_at' => now(),
            'payload' => ['normalized' => [
                ['class' => SubscriptionUpdated::class, 'resource_id' => 'one'],
                ['class' => SubscriptionUpdated::class, 'resource_id' => 'two'],
            ]],
        ]);
        $this->artisanCommand('billing:webhooks:retry')->assertFailed();
        $row->refresh();
        self::assertSame(1, $row->next_event_index);
        $this->artisanCommand('billing:webhooks:retry')->assertSuccessful();

        self::assertSame(['one', 'two', 'two'], array_column($seen, 0));
        self::assertIsString($seen[1][1]);
        self::assertSame($seen[1][1], $seen[2][1]);
        self::assertSame(WebhookStatus::Processed, $row->refresh()->status);
    }

    #[Test]
    public function a_late_event_cannot_overwrite_a_newer_provider_revision(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $synchronizer = app(BillingSynchronizer::class);
        $reference = new SubscriptionReference('known');
        $synchronizer->subscription($user, 'fake', new SubscriptionData($reference, 'default', SubscriptionStatus::Active, providerVersion: 2));
        $handlers = app(WebhookHandlerRegistry::class);
        $handlers->apply('fake', new SubscriptionCanceled('known', [], 3));
        $handlers->apply('fake', new SubscriptionUpdated('known', ['status' => 'active'], 2));
        $synchronizer->subscription($user, 'fake', new SubscriptionData($reference, 'default', SubscriptionStatus::Active, providerVersion: 2));
        self::assertSame(SubscriptionStatus::Canceled, $user->subscription()?->status);
        self::assertFalse($user->subscribed());
    }

    #[Test]
    public function an_unversioned_delivery_refreshes_authoritative_state(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $subscription = $user->newSubscription('default', 'price')->create();
        $driver = Billing::driver();
        self::assertInstanceOf(FakeDriver::class, $driver);
        $driver->cancelSubscription(new SubscriptionReference($subscription->provider_subscription_id), CancellationMode::Immediately);
        app(WebhookHandlerRegistry::class)->apply('fake', new SubscriptionUpdated($subscription->provider_subscription_id, ['status' => 'active']));
        self::assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    /**
     * @return TestResponse<Response>
     */
    private function deliver(string $eventId): TestResponse
    {
        $body = json_encode(['id' => $eventId, 'type' => 'unknown'], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/billing/webhooks/fake', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, 'fake-secret'),
        ], $body);
    }
}

final class CustomWebhookEvent extends WebhookEvent
{
    protected $table = 'custom_webhook_events';
}

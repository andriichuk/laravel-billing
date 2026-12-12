<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Tests;

use Andriichuk\LaravelBilling\Billing;
use Andriichuk\LaravelBilling\Contracts\BillingDriver;
use Andriichuk\LaravelBilling\Contracts\ManagesSubscriptions;
use Andriichuk\LaravelBilling\Data\CreateSubscriptionData;
use Andriichuk\LaravelBilling\Data\ReconciliationResult;
use Andriichuk\LaravelBilling\Data\SubscriptionData;
use Andriichuk\LaravelBilling\Data\UpdateSubscriptionData;
use Andriichuk\LaravelBilling\Enums\CancellationMode;
use Andriichuk\LaravelBilling\Enums\Capability;
use Andriichuk\LaravelBilling\Enums\SubscriptionStatus;
use Andriichuk\LaravelBilling\Exceptions\BillingConflict;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Support\BillingSynchronizer;
use Andriichuk\LaravelBilling\Testing\FakeDriver;
use Andriichuk\LaravelBilling\Tests\Fixtures\User;
use Andriichuk\LaravelBilling\ValueObjects\SubscriptionReference;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class BillingWriteSafetyTest extends TestCase
{
    #[Test]
    public function repeated_customer_creation_preserves_the_provider_identity(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $first = $user->createBillingCustomer();
        $second = $user->createBillingCustomer();
        self::assertSame($first->provider_customer_id, $second->provider_customer_id);
        self::assertCount(1, $this->fake()->store()->customers);
    }

    #[Test]
    public function a_projection_failure_can_recover_the_previously_created_provider_resource(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $failed = false;
        Subscription::creating(function () use (&$failed): void {
            if (! $failed) {
                $failed = true;
                throw new RuntimeException('Projection write failed after the provider created the subscription.');
            }
        });
        try {
            $user->newSubscription('default', 'price')->create();
            self::fail('The projection failure should propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('Projection write failed after the provider created the subscription.', $exception->getMessage());
        }

        self::assertCount(1, $this->fake()->store()->subscriptions);
        self::assertDatabaseCount('billing_subscriptions', 0);
        $user->newSubscription('default', 'price')->create();
        self::assertDatabaseCount('billing_subscriptions', 1);
        self::assertCount(1, $this->fake()->store()->subscriptions);
    }

    #[Test]
    public function a_second_create_cannot_call_the_provider_while_the_first_owns_the_slot(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $fake = new FakeDriver('interleaved', [Capability::Subscriptions]);
        $driver = new class($fake, function () use ($user): void {
            try {
                $user->newSubscription('default', 'price')->driver('interleaved')->create();
                self::fail('A pending slot must block the second provider call.');
            } catch (BillingConflict) {
                // The earlier request has reserved the slot and has yet to project a result.
            }
        }) implements BillingDriver, ManagesSubscriptions
        {

            public function __construct(private FakeDriver $fake, private Closure $interleave) {}

            public function name(): string
            {
                return $this->fake->name();
            }

            public function capabilities(): array
            {
                return $this->fake->capabilities();
            }

            public function supports(Capability $capability): bool
            {
                return $this->fake->supports($capability);
            }

            public function createSubscription(CreateSubscriptionData $data): SubscriptionData
            {
                ($this->interleave)();

                return $this->fake->createSubscription($data);
            }

            public function retrieveSubscription(SubscriptionReference $subscription): SubscriptionData
            {
                return $this->fake->retrieveSubscription($subscription);
            }

            public function updateSubscription(SubscriptionReference $subscription, UpdateSubscriptionData $data): SubscriptionData
            {
                return $this->fake->updateSubscription($subscription, $data);
            }

            public function cancelSubscription(SubscriptionReference $subscription, CancellationMode $mode): SubscriptionData
            {
                return $this->fake->cancelSubscription($subscription, $mode);
            }
        };
        Billing::extend('interleaved', static fn () => $driver);

        $user->newSubscription('default', 'price')->driver('interleaved')->create();
        self::assertCount(1, $fake->store()->subscriptions);
        self::assertDatabaseCount('billing_subscriptions', 1);
    }

    #[Test]
    public function terminated_slots_can_be_reused_and_explicit_replays_find_the_original_purchase(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $first = $user->newSubscription('default', 'one')->idempotencyKey('first')->create();
        $first->cancel(CancellationMode::Immediately);
        $current = $user->newSubscription('default', 'two')->idempotencyKey('second')->create();

        self::assertSame($current->getKey(), $user->subscription()?->getKey());
        self::assertSame($first->getKey(), $user->newSubscription('default', 'one')->idempotencyKey('first')->create()->getKey());
        self::assertDatabaseCount('billing_subscriptions', 2);
        self::assertCount(2, $this->fake()->store()->subscriptions);
        $this->expectException(BillingConflict::class);
        $user->newSubscription('default', 'other')->idempotencyKey('second')->create();
    }

    #[Test]
    public function reconciliation_enforces_the_provider_id_and_checks_established_ownership(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $other = User::query()->create(['name' => 'Grace']);
        $userKey = $user->getKey();
        $otherKey = $other->getKey();
        self::assertIsInt($userKey);
        self::assertIsInt($otherKey);
        $selected = new SubscriptionData(new SubscriptionReference('selected'), 'default', SubscriptionStatus::Active);
        $unselected = new SubscriptionData(new SubscriptionReference('unselected'), 'other', SubscriptionStatus::Active);
        $this->fake()->addReconciliationResult(new ReconciliationResult('subscription', $selected, billableType: $user->getMorphClass(), billableId: (string) $userKey));
        $this->fake()->addReconciliationResult(new ReconciliationResult('subscription', $unselected, billableType: $other->getMorphClass(), billableId: (string) $otherKey));
        $this->artisanCommand('billing:reconcile', ['--model' => 'subscription', '--id' => 'selected'])->assertSuccessful();
        self::assertDatabaseCount('billing_subscriptions', 1);
        self::assertSame('selected', $user->subscription()?->provider_subscription_id);

        $this->expectException(BillingConflict::class);
        app(BillingSynchronizer::class)->subscription($other, 'fake', $selected);
    }

    #[Test]
    public function reconciliation_rejects_inconsistent_resource_types(): void
    {
        $this->fake()->addReconciliationResult(new ReconciliationResult(
            'transaction', new SubscriptionData(new SubscriptionReference('mislabeled'), 'default', SubscriptionStatus::Active),
        ));
        $this->artisanCommand('billing:reconcile', ['--model' => 'transaction'])->assertFailed();
        self::assertDatabaseCount('billing_subscriptions', 0);
    }

    #[Test]
    public function provider_dates_preserve_the_instant_and_expired_past_due_access_ends(): void
    {
        $user = User::query()->create(['name' => 'Ada']);
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        try {
            $ends = new DateTimeImmutable('2030-01-01T12:00:00-05:00');
            $subscription = app(BillingSynchronizer::class)->subscription($user, 'fake', new SubscriptionData(
                new SubscriptionReference('future'), 'default', SubscriptionStatus::PastDue, endsAt: $ends,
            ));
            self::assertSame('2030-01-01 17:00:00', $subscription->getRawOriginal('ends_at'));
            self::assertSame($ends->getTimestamp(), $subscription->fresh()?->ends_at?->getTimestamp());
            $this->travelTo($ends->setTimezone(new DateTimeZone('UTC'))->modify('+1 second'));
            self::assertFalse($user->subscribed());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    private function fake(): FakeDriver
    {
        $driver = Billing::driver();
        self::assertInstanceOf(FakeDriver::class, $driver);

        return $driver;
    }
}

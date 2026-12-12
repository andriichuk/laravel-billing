<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

final class MigrationTest extends TestCase
{
    #[Test]
    public function package_migrations_roll_forward_and_backward(): void
    {
        self::assertTrue(Schema::hasTable('billing_customers'));
        $migration = require __DIR__.'/../database/migrations/2026_01_01_000000_create_billing_tables.php';
        $hardening = require __DIR__.'/../database/migrations/2026_01_02_000000_harden_billing_writes.php';
        $hardening->down();
        $migration->down();
        self::assertFalse(Schema::hasTable('billing_webhook_events'));
        self::assertFalse(Schema::hasTable('billing_customers'));
        $migration->up();
        $hardening->up();
        self::assertTrue(Schema::hasTable('billing_webhook_events'));
    }

    #[Test]
    public function hardening_preserves_subscriptions_from_a_previously_published_schema(): void
    {
        $hardening = require __DIR__.'/../database/migrations/2026_01_02_000000_harden_billing_writes.php';
        $hardening->down();
        Schema::table('billing_subscriptions', static function (Blueprint $table): void {
            $table->unique(['billable_type', 'billable_id', 'driver', 'type'], 'billing_subscriptions_billable_driver_type_unique');
        });
        DB::table('billing_subscriptions')->insert([
            'billable_type' => 'users',
            'billable_id' => 1,
            'driver' => 'fake',
            'type' => 'default',
            'provider_subscription_id' => 'existing',
            'status' => 'active',
        ]);

        $hardening->up();

        self::assertFalse(Schema::hasIndex('billing_subscriptions', 'billing_subscriptions_billable_driver_type_unique'));
        self::assertSame('existing', DB::table('billing_subscriptions')->value('provider_subscription_id'));
        self::assertTrue(Schema::hasTable('billing_creation_operations'));
    }
}

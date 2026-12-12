<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('billing_subscriptions', 'billing_subscriptions_billable_driver_type_unique')) {
            Schema::table('billing_subscriptions', function (Blueprint $table): void {
                $table->dropUnique('billing_subscriptions_billable_driver_type_unique');
            });
        }

        $fields = [
            'billing_customers' => [
                'identifiers' => ['driver' => false, 'provider_customer_id' => false],
                'dates' => ['trial_ends_at'],
            ],
            'billing_subscriptions' => [
                'identifiers' => ['driver' => false, 'provider_subscription_id' => false, 'provider_customer_id' => true, 'provider_product_id' => true, 'provider_price_id' => true, 'type' => false],
                'dates' => ['trial_ends_at', 'next_charge_at', 'ends_at', 'paused_at'],
            ],
            'billing_transactions' => [
                'identifiers' => ['driver' => false, 'provider_transaction_id' => false, 'provider_subscription_id' => true],
                'dates' => ['billed_at'],
            ],
        ];
        $mysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        foreach ($fields as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($mysql, $columns): void {
                $table->unsignedBigInteger('provider_version')->nullable();
                $table->unsignedBigInteger('projection_version')->default(0);
                if ($mysql) {
                    foreach ($columns['identifiers'] as $column => $nullable) {
                        // The former utf8mb4 columns could hold up to 1020 bytes.
                        $table->binary($column, length: 1020)->nullable($nullable)->change();
                    }
                }
                foreach ($columns['dates'] as $column) {
                    $table->dateTime($column)->nullable()->change();
                }
            });
        }

        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->char('current_slot', 64)->nullable()->unique();
        });
        Schema::table('billing_webhook_events', function (Blueprint $table) use ($mysql): void {
            if ($mysql) {
                $table->binary('driver', length: 1020)->change();
                $table->binary('event_key', length: 1020)->change();
                $table->binary('provider_resource_id', length: 1020)->nullable()->change();
            }
            $table->unsignedInteger('next_event_index')->default(0);
            $table->uuid('dispatch_token')->nullable();
            $table->uuid('processing_token')->nullable();
            $table->index(['status', 'updated_at']);
        });
        Schema::create('billing_creation_operations', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->char('slot', 64)->nullable()->unique();
            $table->char('fingerprint', 64);
            $table->uuid('claim')->nullable();
            $table->dateTime('lease_until')->nullable();
            $table->string('model_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_creation_operations');
        Schema::table('billing_webhook_events', function (Blueprint $table): void {
            $table->dropIndex(['status', 'updated_at']);
            $table->dropColumn(['next_event_index', 'dispatch_token', 'processing_token']);
        });
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dropUnique(['current_slot']);
            $table->dropColumn('current_slot');
        });
        foreach (['billing_customers', 'billing_subscriptions', 'billing_transactions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['provider_version', 'projection_version']);
            });
        }
        // Restoring the old index would reject valid history and fail with some morph key types.
    }
};

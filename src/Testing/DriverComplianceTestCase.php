<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Testing;

use Andriichuk\LaravelBilling\Contracts\BillingDriver;
use Andriichuk\LaravelBilling\Contracts\ManagesCustomers;
use Andriichuk\LaravelBilling\Contracts\ManagesSubscriptions;
use Andriichuk\LaravelBilling\Contracts\ManagesTransactions;
use Andriichuk\LaravelBilling\Contracts\ProcessesWebhooks;
use Andriichuk\LaravelBilling\Contracts\ReconcilesResources;
use Andriichuk\LaravelBilling\Contracts\SupportsHostedCheckout;
use Andriichuk\LaravelBilling\Contracts\SupportsInvoices;
use Andriichuk\LaravelBilling\Contracts\SupportsPaymentMethodUpdates;
use Andriichuk\LaravelBilling\Contracts\SupportsPlanChanges;
use Andriichuk\LaravelBilling\Contracts\SupportsProration;
use Andriichuk\LaravelBilling\Contracts\SupportsQuantityChanges;
use Andriichuk\LaravelBilling\Contracts\SupportsRefunds;
use Andriichuk\LaravelBilling\Contracts\SupportsSubscriptionPausing;
use Andriichuk\LaravelBilling\Contracts\SupportsSubscriptionTrials;
use Andriichuk\LaravelBilling\Contracts\SupportsUsageBilling;
use Andriichuk\LaravelBilling\Enums\Capability;
use PHPUnit\Framework\TestCase;

/**
 * A small, reusable baseline for external driver packages. Driver packages may
 * extend this class and add capability-specific lifecycle and webhook tests.
 */
abstract class DriverComplianceTestCase extends TestCase
{
    abstract protected function driver(): BillingDriver;

    public function test_driver_identity_is_stable(): void
    {
        $name = $this->driver()->name();
        self::assertNotSame('', trim($name));
        self::assertSame($name, $this->driver()->name());
    }

    public function test_reported_capabilities_are_unique_enum_values(): void
    {
        $driver = $this->driver();
        $capabilities = $driver->capabilities();
        self::assertCount(count(array_unique(array_map(static fn (Capability $capability): string => $capability->value, $capabilities))), $capabilities);
        foreach (Capability::cases() as $capability) {
            $advertised = in_array($capability, $capabilities, true);
            self::assertSame($advertised, $driver->supports($capability), $capability->value);
            if ($advertised) {
                $contract = match ($capability) {
                    Capability::Customers => ManagesCustomers::class,
                    Capability::Subscriptions => ManagesSubscriptions::class,
                    Capability::Transactions => ManagesTransactions::class,
                    Capability::Webhooks => ProcessesWebhooks::class,
                    Capability::Reconciliation => ReconcilesResources::class,
                    Capability::SubscriptionTrials => SupportsSubscriptionTrials::class,
                    Capability::PlanChanges => SupportsPlanChanges::class,
                    Capability::QuantityChanges => SupportsQuantityChanges::class,
                    Capability::Proration => SupportsProration::class,
                    Capability::SubscriptionPausing => SupportsSubscriptionPausing::class,
                    Capability::HostedCheckout => SupportsHostedCheckout::class,
                    Capability::Refunds => SupportsRefunds::class,
                    Capability::Invoices => SupportsInvoices::class,
                    Capability::UsageBilling => SupportsUsageBilling::class,
                    Capability::PaymentMethodUpdates => SupportsPaymentMethodUpdates::class,

                };
                self::assertInstanceOf($contract, $driver);
            }
        }
    }
}

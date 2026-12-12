<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Tests;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\BillingServiceProvider;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ProductionDefaultsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [BillingServiceProvider::class];
    }

    #[Test]
    public function a_fresh_install_requires_explicit_billing_and_does_not_expose_ingress(): void
    {
        $billing = app(BillingManager::class);
        self::assertNotContains('fake', $billing->registeredDrivers());
        self::assertNull(app('router')->getRoutes()->getByName('billing.webhooks'));
        self::assertNull(config('billing.default'));
        $this->expectException(InvalidArgumentException::class);
        $billing->driver();
    }

    #[Test]
    public function enabling_the_fake_in_config_does_not_register_it_in_production(): void
    {
        app()->instance('env', 'production');
        config()->set('billing.drivers.fake', ['enabled' => true, 'secret' => 'local-only']);
        self::assertNotContains('fake', app(BillingManager::class)->registeredDrivers());
    }
}

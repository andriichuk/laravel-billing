<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Tests;

use Andriichuk\LaravelBilling\BillingServiceProvider;
use Andriichuk\LaravelBilling\Concerns\Billable;
use Andriichuk\LaravelBilling\Enums\CancellationMode;
use Andriichuk\LaravelBilling\Enums\WebhookStatus;
use Andriichuk\LaravelBilling\Models\WebhookEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class DatabaseIntegrationTest extends TestCase
{
    private string $databasePath;

    protected function getPackageProviders($app): array
    {
        return [BillingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->databasePath = sys_get_temp_dir().'/laravel-billing-consumer-'.Str::uuid();
        (new Filesystem)->makeDirectory($this->databasePath.'/migrations', recursive: true);
        $app->useDatabasePath($this->databasePath);
        $driver = getenv('BILLING_TEST_DATABASE_DRIVER') ?: 'sqlite';
        $database = match ($driver) {
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'pgsql', 'mysql' => [
                'driver' => $driver,
                'host' => getenv('BILLING_TEST_DATABASE_HOST') ?: '127.0.0.1',
                'port' => getenv('BILLING_TEST_DATABASE_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
                'database' => 'laravel_billing_test',
                'username' => getenv('BILLING_TEST_DATABASE_USER') ?: 'billing',
                'password' => getenv('BILLING_TEST_DATABASE_PASSWORD') ?: '',
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            default => throw new \InvalidArgumentException('Unexpected integration fixture database driver.'),
        };
        $app['config']->set('database.default', 'billing_test');
        $app['config']->set('database.connections.billing_test', $database);
        $app['config']->set('billing.drivers.fake', ['enabled' => true, 'secret' => 'fixture-secret']);
        $app['config']->set('billing.webhooks.enabled', true);
        $app['config']->set('billing.webhooks.drivers', ['fake']);
        $app['config']->set('billing.webhooks.connection', 'billing_test');
        $app['config']->set('billing.webhooks.queue', 'billing-test');
        $app['config']->set('queue.connections.billing_test', [
            'driver' => 'database',
            'connection' => 'billing_test',
            'table' => 'billing_test_jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
    }

    #[Test]
    public function published_uuid_migrations_and_the_database_worker_support_recovery_and_exact_event_keys(): void
    {
        $paths = ['--path' => [$this->databasePath.'/migrations'], '--realpath' => true, '--force' => true];
        Builder::morphUsingUuids();
        $console = app(Kernel::class);
        $ownsDatabase = false;

        try {
            self::assertFalse(Schema::hasTable('billing_webhook_events'), 'The integration suite needs a disposable billing database.');
            self::assertFalse(Schema::hasTable('billing_test_jobs'), 'The integration job table already exists.');
            self::assertFalse(Schema::hasTable('billing_test_users'), 'The integration user table already exists.');
            $ownsDatabase = true;
            self::assertSame(0, $console->call('vendor:publish', ['--tag' => 'billing-migrations']));
            self::assertSame(0, $console->call('migrate', $paths), $console->output());
            Schema::create('billing_test_jobs', static function (Blueprint $table): void {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });

            Schema::create('billing_test_users', static function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });

            $billable = UuidBillingConsumer::query()->create(['id' => (string) Str::uuid()]);
            $customer = $billable->createBillingCustomer('fake');
            self::assertSame($customer->getKey(), $billable->createBillingCustomer('fake')->getKey());
            $first = $billable->newSubscription('default', 'old')->driver('fake')->create();
            $first->cancel(CancellationMode::Immediately);
            $current = $billable->newSubscription('default', 'new')->driver('fake')->create();
            self::assertSame($current->getKey(), $billable->subscription(driver: 'fake')?->getKey());
            $this->assertDatabaseCount('billing_subscriptions', 2);

            foreach (['CaseKey', 'casekey'] as $key) {
                $body = json_encode(['id' => $key, 'type' => 'unknown'], JSON_THROW_ON_ERROR);
                $this->call('POST', '/billing/webhooks/fake', [], [], [], [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, 'fixture-secret'),
                ], $body)->assertNoContent();
            }
            $this->assertDatabaseCount('billing_test_jobs', 2);
            $this->assertDatabaseCount('billing_webhook_events', 2);

            WebhookEvent::query()->where('event_key', 'CaseKey')->update(['updated_at' => now()->subHour()]);
            self::assertSame(0, $console->call('billing:webhooks:retry', ['--pending' => true]), $console->output());
            $this->assertDatabaseCount('billing_test_jobs', 3);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                self::assertSame(0, $console->call('queue:work', [
                    'connection' => 'billing_test', '--queue' => 'billing-test', '--once' => true, '--tries' => 1,
                ]), $console->output());
            }
            self::assertSame([1, 1], WebhookEvent::query()->orderBy('id')->pluck('attempts')->all());
            self::assertSame(2, WebhookEvent::query()->where('status', WebhookStatus::Ignored)->count());
            $this->assertDatabaseCount('billing_test_jobs', 0);
        } finally {
            Builder::defaultMorphKeyType('int');
            if ($ownsDatabase) {
                $console->call('migrate:rollback', $paths);
                Schema::dropIfExists('billing_test_jobs');
                Schema::dropIfExists('billing_test_users');
            }
            File::deleteDirectory($this->databasePath);
        }
    }
}

final class UuidBillingConsumer extends Model
{
    use Billable;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'billing_test_users';

    protected $keyType = 'string';

    protected $guarded = [];
}

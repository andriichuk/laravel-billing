<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Support;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\Contracts\ReconcilesResources;
use Andriichuk\LaravelBilling\Contracts\ResolvesReconciliationBillables;
use Andriichuk\LaravelBilling\Data\CustomerData;
use Andriichuk\LaravelBilling\Data\ReconciliationRequest;
use Andriichuk\LaravelBilling\Data\ReconciliationResult;
use Andriichuk\LaravelBilling\Data\ReconciliationSummary;
use Andriichuk\LaravelBilling\Data\SubscriptionData;
use Andriichuk\LaravelBilling\Data\TransactionData;
use Andriichuk\LaravelBilling\Enums\Capability;
use Andriichuk\LaravelBilling\Exceptions\BillingConflict;
use Andriichuk\LaravelBilling\Exceptions\BillingResourceNotFound;
use Andriichuk\LaravelBilling\Exceptions\InvalidBillingPayload;
use Andriichuk\LaravelBilling\Exceptions\UnsupportedCapability;
use Andriichuk\LaravelBilling\Models\Customer;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Models\Transaction;
use Illuminate\Database\Eloquent\Model;

final class ReconciliationService
{
    public function __construct(
        private readonly BillingManager $billing,
        private readonly BillingSynchronizer $synchronizer,
        private readonly ResolvesReconciliationBillables $resolver,
    ) {}

    public function run(string $driverName, ReconciliationRequest $request, ?callable $reporter = null): ReconciliationSummary
    {
        $driver = $this->billing->require(Capability::Reconciliation, $driverName);

        if (! $driver instanceof ReconcilesResources) {
            throw UnsupportedCapability::for($driver, Capability::Reconciliation);
        }

        $reconciled = 0;
        $unchanged = 0;
        $skipped = 0;

        $targetVersion = null;
        if ($request->model !== null && $request->id !== null) {
            $target = $this->synchronizer->prototype($request->model);
            $existing = $this->synchronizer->resource($target, $driverName, (string) $request->id)->first();
            $targetVersion = $existing === null ? 0 : $this->synchronizer->version($existing);
        }

        foreach ($driver->reconcile($request) as $result) {
            $type = match (true) {
                $result->resource instanceof CustomerData => 'customer',
                $result->resource instanceof SubscriptionData => 'subscription',
                $result->resource instanceof TransactionData => 'transaction',
            };
            if ($result->model !== $type) {
                throw InvalidBillingPayload::because('The reconciliation resource does not match the result model.');
            }

            if ($request->model !== null && $request->model !== $result->model) {
                continue;
            }

            if ($request->id !== null && (string) $request->id !== $result->resource->reference->id) {
                continue;
            }

            $prototype = $this->synchronizer->prototype($type);
            $existing = $this->synchronizer->resource($prototype, $driverName, $result->resource->reference->id)->first();
            $billable = $this->billable($driverName, $result, $existing);

            if ($billable === null) {
                $processed = $result->skipped(sprintf(
                    'No billable could be resolved for %s [%s].',
                    $result->model,
                    $result->resource->reference->id,
                ));
                $skipped++;

                if ($reporter !== null) {
                    call_user_func($reporter, $processed, $request->dryRun);
                }

                continue;
            }

            $changed = $request->dryRun
                ? $this->wouldChange($billable, $driverName, $result)
                : $this->apply($billable, $driverName, $result, $prototype, $existing, $targetVersion, $request->force);
            $processed = $result->processed($changed);

            if ($changed) {
                $reconciled++;
            } else {
                $unchanged++;
            }

            if ($reporter !== null) {
                call_user_func($reporter, $processed, $request->dryRun);
            }
        }

        return new ReconciliationSummary($reconciled, $unchanged, $skipped);
    }

    private function apply(
        Model $billable,
        string $driver,
        ReconciliationResult $result,
        Customer|Subscription|Transaction $prototype,
        Customer|Subscription|Transaction|null $existing,
        ?int $observed,
        bool $force,
    ): bool {
        $data = $result->resource;
        if ($observed === null) {
            $observed = $existing === null ? 0 : $this->synchronizer->version($existing);
            if ($existing !== null && ($data->providerVersion === null || $existing->getAttribute('provider_version') === null)) {
                $data = $this->synchronizer->retrieve($driver, $prototype, $data->reference->id);
            }
        }
        $model = $this->synchronizer->projectAfterRequest($billable, $driver, $data, $observed, $force);

        return $this->synchronizer->hasProjectionChanges($model);
    }

    private function wouldChange(Model $billable, string $driver, ReconciliationResult $result): bool
    {
        return match (true) {
            $result->resource instanceof CustomerData => $this->synchronizer->customerWouldChange($billable, $driver, $result->resource),
            $result->resource instanceof SubscriptionData => $this->synchronizer->subscriptionWouldChange($billable, $driver, $result->resource),
            $result->resource instanceof TransactionData => $this->synchronizer->transactionWouldChange($billable, $driver, $result->resource),
        };
    }

    private function billable(string $driver, ReconciliationResult $result, Customer|Subscription|Transaction|null $existing): ?Model
    {
        if ($existing !== null) {
            $owner = $existing->billable()->first();
            if ($owner !== null && ($result->billableType !== null || $result->billableId !== null)) {
                $suggested = $this->synchronizer->billable($result->billableType, $result->billableId);
                if (! $owner->is($suggested)) {
                    throw new BillingConflict('The reconciliation result names a different billable owner.');
                }
            }

            return $owner;
        }
        if ($result->billableType !== null || $result->billableId !== null) {
            try {
                return $this->synchronizer->billable($result->billableType, $result->billableId);
            } catch (BillingResourceNotFound) {
                return null;
            }
        }

        $data = $result->resource;
        $related = $this->synchronizer->relatedOwner(
            $driver,
            $data instanceof SubscriptionData ? $data->customerId : null,
            $data instanceof TransactionData ? $data->subscriptionId : null,
        );

        return $related?->billable()->first() ?? $this->resolver->resolve($driver, $result->model, $data);
    }
}

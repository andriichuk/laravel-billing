<?php

declare(strict_types=1);

namespace Andriichuk\LaravelBilling\Webhooks;

use Andriichuk\LaravelBilling\BillingManager;
use Andriichuk\LaravelBilling\Contracts\HandlesWebhookProbes;
use Andriichuk\LaravelBilling\Data\WebhookRequest;
use Andriichuk\LaravelBilling\Exceptions\InvalidWebhookSignature;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WebhookController
{
    public function __invoke(Request $request, string $driver, WebhookProcessor $processor, BillingManager $billing): Response
    {
        $enabled = config('billing.webhooks.drivers', []);
        if (config('billing.webhooks.enabled') !== true || ! is_array($enabled)
            || ! in_array($driver, $enabled, true) || ! in_array($driver, $billing->registeredDrivers(), true)
            || ($driver === 'fake' && ! app()->environment('local', 'testing'))) {
            return response('', 404);
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[$name] = array_map('strval', $values);
        }
        $webhook = new WebhookRequest($request->getMethod(), $request->getContent(), $headers, $request->ip(), new DateTimeImmutable);
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $instance = $billing->driver($driver);

            return $instance instanceof HandlesWebhookProbes && $instance->handlesWebhookProbe($webhook)
                ? response('', 200)
                : response('', 405)->header('Allow', 'POST');
        }

        try {
            $processor->receive($driver, $webhook);
        } catch (InvalidWebhookSignature) {
            return response('', 400);
        }

        return response('', 204);
    }
}

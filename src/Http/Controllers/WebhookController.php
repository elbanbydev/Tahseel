<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentPending;
use Tahseel\Events\PaymentRefunded;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Events\PaymentVoided;
use Tahseel\Events\WebhookReceived;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\TahseelManager;

/**
 * Receives gateway callbacks: verifies the signature, drops replays, and
 * dispatches an event. Nothing is trusted before verification.
 */
final readonly class WebhookController
{
    public function __construct(
        private TahseelManager $tahseel,
        private Dispatcher $events,
        private CacheFactory $cache,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $name = $request->route('gateway');
        $name = is_string($name) && $name !== '' ? $name : $this->tahseel->getDefaultDriver();

        try {
            $event = $this->tahseel->gateway($name)->verifyAndParseWebhook($request->all(), $request->query(), $request->headers->all());
        } catch (InvalidSignatureException $exception) {
            return response()->json(['status' => 'rejected', 'message' => $exception->getMessage()], 401);
        } catch (InvalidWebhookException|GatewayException $exception) {
            return response()->json(['status' => 'invalid', 'message' => $exception->getMessage()], 400);
        }

        if ($this->isDuplicate($event)) {
            return response()->json(['status' => 'duplicate']);
        }

        $this->events->dispatch(new WebhookReceived($event));
        $this->events->dispatch($this->paymentEvent($event));

        return response()->json(['status' => 'ok']);
    }

    private function paymentEvent(WebhookEvent $event): object
    {
        return match ($event->status) {
            PaymentStatus::Succeeded => new PaymentSucceeded($event),
            PaymentStatus::Failed => new PaymentFailed($event),
            PaymentStatus::Refunded => new PaymentRefunded($event),
            PaymentStatus::Voided => new PaymentVoided($event),
            PaymentStatus::Pending => new PaymentPending($event),
        };
    }

    private function isDuplicate(WebhookEvent $event): bool
    {
        $config = config('tahseel.webhooks');

        if (! is_array($config) || ! (bool) ($config['deduplicate'] ?? true)) {
            return false;
        }

        $store = $config['store'] ?? null;
        $cache = is_string($store) && $store !== '' ? $this->cache->store($store) : $this->cache->store();
        $ttl = (int) ($config['dedupe_ttl'] ?? 172800);

        return ! $cache->add('tahseel:webhook:'.$event->gateway.':'.$event->transactionId, true, $ttl);
    }
}

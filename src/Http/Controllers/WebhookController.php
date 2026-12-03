<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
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
use Tahseel\Webhooks\WebhookGuard;

/**
 * Receives gateway callbacks: verifies the signature, drops replays, and
 * dispatches an event. Nothing is trusted before verification.
 */
final readonly class WebhookController
{
    public function __construct(
        private TahseelManager $tahseel,
        private Dispatcher $events,
        private WebhookGuard $guard,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $name = $request->route('gateway');
        $name = is_string($name) && $name !== '' ? $name : $this->tahseel->getDefaultDriver();

        try {
            $gateway = $this->tahseel->gateway($name);
        } catch (InvalidArgumentException) {
            return response()->json(['status' => 'invalid', 'message' => 'Unknown gateway ['.mb_substr($name, 0, 40).'].'], 404);
        }

        try {
            $payload = $request->all();

            // Gateways that sign the raw body need it verbatim: Checkout.com
            // HMACs the exact bytes, and HyperPay's body is a raw hex string
            // that parses to nothing. Hand it over as _raw either way.
            $raw = $request->getContent();

            if ($raw !== '') {
                $payload['_raw'] = $raw;
            }

            $event = $gateway->verifyAndParseWebhook($payload, $request->query(), $request->headers->all());
        } catch (InvalidSignatureException $exception) {
            return response()->json(['status' => 'rejected', 'message' => $exception->getMessage()], 401);
        } catch (InvalidWebhookException|GatewayException $exception) {
            return response()->json(['status' => 'invalid', 'message' => $exception->getMessage()], 400);
        }

        if ($this->guard->isDuplicate($event)) {
            return response()->json(['status' => 'duplicate']);
        }

        if ($this->guard->isStale($event)) {
            return response()->json(['status' => 'stale']);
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
}

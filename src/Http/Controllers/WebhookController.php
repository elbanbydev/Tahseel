<?php

declare(strict_types=1);

namespace Paykit\Http\Controllers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Paykit\Data\WebhookEvent;
use Paykit\Enums\PaymentStatus;
use Paykit\Events\PaymentFailed;
use Paykit\Events\PaymentPending;
use Paykit\Events\PaymentRefunded;
use Paykit\Events\PaymentSucceeded;
use Paykit\Events\PaymentVoided;
use Paykit\Events\WebhookReceived;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidSignatureException;
use Paykit\Exceptions\InvalidWebhookException;
use Paykit\PaykitManager;
use Paykit\Webhooks\WebhookGuard;

/**
 * Receives gateway callbacks: verifies the signature, drops replays, and
 * dispatches an event. Nothing is trusted before verification.
 */
final readonly class WebhookController
{
    public function __construct(
        private PaykitManager $paykit,
        private Dispatcher $events,
        private WebhookGuard $guard,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $name = $request->route('gateway');
        $name = is_string($name) && $name !== '' ? $name : $this->paykit->getDefaultDriver();

        try {
            $gateway = $this->paykit->gateway($name);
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

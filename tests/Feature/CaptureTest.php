<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Contracts\Gateway;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\UnsupportedOperationException;
use Tahseel\Facades\Tahseel;

it('captures a Paymob authorization in full', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/capture.json'), 201),
    ]);

    $result = Tahseel::capture(CaptureRequest::forTransaction('555123456'), 'paymob');

    expect($result->gateway)->toBe('paymob')
        ->and($result->operation)->toBe('capture')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->succeeded())->toBeTrue()
        ->and($result->transactionId)->toBe('555123458')
        ->and($result->orderId)->toBe('987654321')
        ->and($result->amount?->minor)->toBe(25000)
        ->and($result->raw['is_capture'])->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://accept.paymob.com/api/acceptance/capture'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Token sk_test_abc123')
        && $request['transaction_id'] === 555123456
        && ! isset($request['amount_cents'])
        && ! isset($request['auth_token']));
});

it('sends a partial capture amount in piastres', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/capture.json'), 201),
    ]);

    Tahseel::capture(CaptureRequest::forTransaction('555123456', Money::of('100.00')), 'paymob');

    Http::assertSent(fn (Request $request): bool => $request['amount_cents'] === 10000);
});

it('mints a Paymob auth token for a capture when an API key is configured', function () {
    config()->set('tahseel.drivers.paymob.api_key', 'api-key-123');

    Http::fake([
        'accept.paymob.com/api/auth/tokens' => Http::response(['token' => 'auth-token-1'], 200),
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/capture.json'), 201),
    ]);

    Tahseel::capture(CaptureRequest::forTransaction('555123456'), 'paymob');

    Http::assertSentCount(2);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/acceptance/capture')
        && ($request['auth_token'] ?? null) === 'auth-token-1');
});

it('refuses a capture without a numeric transaction id', function () {
    Tahseel::capture(CaptureRequest::forTransaction('ORDER-1042'), 'paymob');
})->throws(InvalidPaymentRequestException::class);

it('refuses a capture amount of zero', function () {
    CaptureRequest::forTransaction('555123456', Money::minor(0));
})->throws(InvalidPaymentRequestException::class);

it('refuses a capture on a driver that does not support it', function () {
    Tahseel::extend('plain', fn (): Gateway => new class implements Gateway
    {
        public function name(): string
        {
            return 'plain';
        }

        public function createPayment(PaymentRequest $request): PaymentSession
        {
            throw new RuntimeException('not used');
        }

        public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
        {
            throw new RuntimeException('not used');
        }
    });

    Tahseel::capture(CaptureRequest::forTransaction('1'), 'plain');
})->throws(UnsupportedOperationException::class);

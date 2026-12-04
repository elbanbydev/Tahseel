<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\RefundRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Xendit\XenditGateway;

function xenditRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::minor(9500, 'IDR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '08123456789', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
    );
}

/**
 * @return array<string, array<string>>
 */
function xenditHeaders(string $token = 'xendit-callback-token'): array
{
    return ['x-callback-token' => [$token]];
}

it('resolves the xendit driver by name', function () {
    expect(Tahseel::gateway('xendit'))->toBeInstanceOf(XenditGateway::class)
        ->and(Tahseel::gateway('xendit')->name())->toBe('xendit');
});

it('creates a payment session and returns the hosted link', function () {
    Http::fake([
        'api.xendit.co/sessions' => Http::response($this->fixture('xendit/session-created.json'), 200),
    ]);

    $session = Tahseel::gateway('xendit')->createPayment(xenditRequest());

    expect($session->gateway)->toBe('xendit')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->intentionId)->toBe('ps-661f87c614802d6c402cd82d')
        ->and($session->checkoutUrl)->toBe('https://xen.to/kGxPCi60')
        ->and($session->expiresAt)->toBe('2027-12-31T23:59:59Z');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.xendit.co/sessions'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('xnd_development_secret_key:'))
        && $request->hasHeader('api-version', '2024-11-11')
        && $request['reference_id'] === 'ORDER-6112'
        && $request['mode'] === 'PAYMENT_LINK'
        && $request['amount'] === 9500
        && $request['currency'] === 'IDR'
        && $request['country'] === 'ID'
        && $request['success_return_url'] === 'https://example.test/checkout/done'
        && $request['cancel_return_url'] === 'https://example.test/checkout/cancelled');
});

it('demands the callback token it needs to authenticate webhooks', function () {
    config()->set('tahseel.drivers.xendit.callback_token', null);

    Tahseel::gateway('xendit')->createPayment(xenditRequest());
})->throws(ConfigurationException::class);

it('parses a completed session and keeps the payment id for refunds', function () {
    Http::fake();

    $event = Tahseel::gateway('xendit')->verifyAndParseWebhook(
        $this->fixture('xendit/session-completed.json'),
        [],
        xenditHeaders(),
    );

    expect($event->gateway)->toBe('xendit')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('py-661f87c614802d6c402cd82d')
        ->and($event->orderId)->toBe('ps-661f87c614802d6c402cd82d')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount?->toMinor())->toBe(9500)
        ->and($event->amount?->currency)->toBe('IDR');

    Http::assertNothingSent();
});

it('rejects a webhook with the wrong callback token', function () {
    expect(fn () => Tahseel::gateway('xendit')->verifyAndParseWebhook(
        $this->fixture('xendit/session-completed.json'),
        [],
        xenditHeaders('guessed-token'),
    ))->toThrow(InvalidSignatureException::class);
});

it('rejects a webhook with no callback token', function () {
    expect(fn () => Tahseel::gateway('xendit')->verifyAndParseWebhook($this->fixture('xendit/session-completed.json')))
        ->toThrow(InvalidSignatureException::class);
});

it('maps an expired session to failed', function () {
    $event = Tahseel::gateway('xendit')->verifyAndParseWebhook(
        $this->fixture('xendit/session-expired.json'),
        [],
        xenditHeaders(),
    );

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->success)->toBeFalse();
});

it('does not treat a completed event with an unpaid status as paid', function () {
    $payload = $this->fixture('xendit/session-completed.json');
    $payload['data']['status'] = 'ACTIVE';

    $event = Tahseel::gateway('xendit')->verifyAndParseWebhook($payload, [], xenditHeaders());

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse();
});

it('refuses an event type it does not understand', function () {
    Tahseel::gateway('xendit')->verifyAndParseWebhook(
        ['event' => 'payment.captured', 'data' => ['payment_session_id' => 'ps-1']],
        [],
        xenditHeaders(),
    );
})->throws(InvalidWebhookException::class);

it('refuses a session status outside the documented set', function () {
    $payload = $this->fixture('xendit/session-completed.json');
    $payload['data']['status'] = 'SETTLED';

    Tahseel::gateway('xendit')->verifyAndParseWebhook($payload, [], xenditHeaders());
})->throws(InvalidWebhookException::class);

it('refunds by payment id with the documented reason enum', function () {
    Http::fake([
        'api.xendit.co/refunds' => Http::response($this->fixture('xendit/refund-succeeded.json'), 200),
    ]);

    $result = Tahseel::gateway('xendit')->refund(new RefundRequest(
        transactionId: 'py-661f87c614802d6c402cd82d',
        amount: Money::minor(9500, 'IDR'),
        reason: 'customer asked',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('rfd-1402feb0-8b79-85ae-9d1e-e69394d3949c')
        ->and($result->orderId)->toBe('py-661f87c614802d6c402cd82d');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.xendit.co/refunds'
        && $request->hasHeader('api-version', '2024-11-11')
        && $request['payment_id'] === 'py-661f87c614802d6c402cd82d'
        && $request['amount'] === 9500
        && $request['reason'] === 'REQUESTED_BY_CUSTOMER');
});

it('passes a documented reason code straight through', function () {
    Http::fake([
        'api.xendit.co/refunds' => Http::response($this->fixture('xendit/refund-succeeded.json'), 200),
    ]);

    Tahseel::gateway('xendit')->refund(new RefundRequest(
        transactionId: 'py-661f87c614802d6c402cd82d',
        amount: Money::minor(9500, 'IDR'),
        reason: 'DUPLICATE',
    ));

    Http::assertSent(fn (Request $request): bool => $request['reason'] === 'DUPLICATE');
});

it('reports a pending refund as pending', function () {
    Http::fake([
        'api.xendit.co/refunds' => Http::response($this->fixture('xendit/refund-pending.json'), 200),
    ]);

    $result = Tahseel::gateway('xendit')->refund(new RefundRequest(
        transactionId: 'py-661f87c614802d6c402cd82d',
        amount: Money::minor(9500, 'IDR'),
    ));

    expect($result->status)->toBe(PaymentStatus::Pending);
});

it('demands an explicit amount for a refund', function () {
    Tahseel::gateway('xendit')->refund(new RefundRequest(transactionId: 'py-661f87c614802d6c402cd82d'));
})->throws(InvalidPaymentRequestException::class);

it('demands the xendit payment id for a refund', function () {
    Tahseel::gateway('xendit')->refund(new RefundRequest(orderId: '  ', amount: Money::minor(1, 'IDR')));
})->throws(InvalidPaymentRequestException::class);

it('surfaces a xendit error instead of inventing a status', function () {
    Http::fake([
        'api.xendit.co/sessions' => Http::response([
            'error_code' => 'API_VALIDATION_ERROR',
            'message' => 'There was an error with the format submitted to the server.',
        ], 400),
    ]);

    Tahseel::gateway('xendit')->createPayment(xenditRequest());
})->throws(GatewayException::class);

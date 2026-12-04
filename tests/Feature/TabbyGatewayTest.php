<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Paykit\Data\CaptureRequest;
use Paykit\Data\Customer;
use Paykit\Data\Money;
use Paykit\Data\PaymentRequest;
use Paykit\Data\RefundRequest;
use Paykit\Enums\PaymentStatus;
use Paykit\Exceptions\ConfigurationException;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidPaymentRequestException;
use Paykit\Exceptions\InvalidSignatureException;
use Paykit\Exceptions\InvalidWebhookException;
use Paykit\Facades\Paykit;
use Paykit\Gateways\Tabby\TabbyGateway;

function tabbyRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'order-1001',
        amount: Money::minor(34000, 'AED'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+971500000001', email: 'otp.success@tabby.ai'),
        description: 'Sneakers',
    );
}

/**
 * @return array<string, array<string>>
 */
function tabbyHeaders(): array
{
    return ['X-Auth-Key' => ['tabby-webhook-secret']];
}

it('resolves the tabby driver by name', function () {
    expect(Paykit::gateway('tabby'))->toBeInstanceOf(TabbyGateway::class)
        ->and(Paykit::gateway('tabby')->name())->toBe('tabby');
});

it('creates a session and returns the hosted checkout url', function () {
    Http::fake([
        'api.tabby.ai/api/v2/checkout' => Http::response($this->fixture('tabby/session-created.json'), 200),
    ]);

    $session = Paykit::gateway('tabby')->createPayment(tabbyRequest());

    expect($session->gateway)->toBe('tabby')
        ->and($session->intentionId)->toBe('3b0a1c2e-0000-4000-8000-000000000002')
        ->and($session->checkoutUrl)->toBe('https://checkout.tabby.ai/pay/3b0a1c2e-0000-4000-8000-000000000002');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.tabby.ai/api/v2/checkout'
        && $request->hasHeader('Authorization', 'Bearer sk_test_0192a1b2c3d4')
        && $request['merchant_code'] === 'merchant-ae'
        && $request['lang'] === 'en'
        && $request['payment']['amount'] === '340.00'
        && $request['payment']['currency'] === 'AED'
        && $request['payment']['buyer']['phone'] === '+971500000001'
        && $request['payment']['order']['reference_id'] === 'order-1001'
        && $request['payment']['order']['items'][0]['unit_price'] === '340.00'
        && $request['merchant_urls']['success'] === 'https://example.test/checkout/done');
});

it('reports a rejected session instead of inventing a checkout page', function () {
    Http::fake([
        'api.tabby.ai/api/v2/checkout' => Http::response($this->fixture('tabby/session-rejected.json'), 200),
    ]);

    Paykit::gateway('tabby')->createPayment(tabbyRequest());
})->throws(GatewayException::class);

it('demands the merchant code', function () {
    config()->set('paykit.drivers.tabby.merchant_code', null);

    Paykit::gateway('tabby')->createPayment(tabbyRequest());
})->throws(ConfigurationException::class);

it('treats an authorized payment as pending, not paid', function () {
    $event = Paykit::gateway('tabby')->verifyAndParseWebhook($this->fixture('tabby/webhook-authorized.json'), [], tabbyHeaders());

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse()
        ->and($event->transactionId)->toBe('3b0a1c2e-0000-4000-8000-000000000002')
        ->and($event->reference)->toBe('order-1001')
        ->and($event->amount?->toMinor())->toBe(34000)
        ->and($event->amount?->currency)->toBe('AED');
});

it('treats a closed payment as paid', function () {
    $event = Paykit::gateway('tabby')->verifyAndParseWebhook($this->fixture('tabby/webhook-closed.json'), [], tabbyHeaders());

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue();
});

it('rejects a notification whose auth header does not match', function () {
    Paykit::gateway('tabby')->verifyAndParseWebhook(
        $this->fixture('tabby/webhook-closed.json'),
        [],
        ['X-Auth-Key' => ['wrong-secret']],
    );
})->throws(InvalidSignatureException::class);

it('rejects a notification with no auth header at all', function () {
    Paykit::gateway('tabby')->verifyAndParseWebhook($this->fixture('tabby/webhook-closed.json'));
})->throws(InvalidSignatureException::class);

it('demands the webhook auth value in configuration', function () {
    config()->set('paykit.drivers.tabby.webhook_auth_value', null);

    Paykit::gateway('tabby')->verifyAndParseWebhook($this->fixture('tabby/webhook-closed.json'), [], tabbyHeaders());
})->throws(ConfigurationException::class);

it('refuses a status outside the documented set', function () {
    $payload = $this->fixture('tabby/webhook-closed.json');
    $payload['status'] = 'settled';

    Paykit::gateway('tabby')->verifyAndParseWebhook($payload, [], tabbyHeaders());
})->throws(InvalidWebhookException::class);

it('captures an authorised payment', function () {
    Http::fake([
        'api.tabby.ai/api/v2/payments/*/captures' => Http::response($this->fixture('tabby/capture-response.json'), 200),
    ]);

    $result = Paykit::gateway('tabby')->capture(new CaptureRequest(
        transactionId: '3b0a1c2e-0000-4000-8000-000000000002',
        amount: Money::minor(34000, 'AED'),
    ));

    expect($result->status)->toBe(PaymentStatus::Succeeded);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.tabby.ai/api/v2/payments/3b0a1c2e-0000-4000-8000-000000000002/captures'
        && $request['amount'] === '340.00'
        && is_string($request['reference_id']));
});

it('refunds a closed payment with the amount Tabby requires', function () {
    Http::fake([
        'api.tabby.ai/api/v2/payments/*/refunds' => Http::response($this->fixture('tabby/refund-response.json'), 200),
    ]);

    $result = Paykit::gateway('tabby')->refund(new RefundRequest(
        transactionId: '3b0a1c2e-0000-4000-8000-000000000002',
        amount: Money::minor(34000, 'AED'),
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('3b0a1c2e-0000-4000-8000-000000000002');

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '340.00'
        && is_string($request['reference_id']));
});

it('refuses a refund with no amount, because Tabby has no amount-less full refund', function () {
    Paykit::gateway('tabby')->refund(new RefundRequest(transactionId: '3b0a1c2e-0000-4000-8000-000000000002'));
})->throws(InvalidPaymentRequestException::class);

it('surfaces a tabby error instead of inventing a session', function () {
    Http::fake([
        'api.tabby.ai/api/v2/checkout' => Http::response(['error' => 'invalid'], 400),
    ]);

    Paykit::gateway('tabby')->createPayment(tabbyRequest());
})->throws(GatewayException::class);

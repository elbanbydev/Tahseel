<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Paykit\Data\Customer;
use Paykit\Data\Money;
use Paykit\Data\PaymentRequest;
use Paykit\Enums\PaymentStatus;
use Paykit\Exceptions\ConfigurationException;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidSignatureException;
use Paykit\Exceptions\InvalidWebhookException;
use Paykit\Facades\Paykit;
use Paykit\Gateways\Viva\VivaGateway;

function vivaRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::minor(9500, 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '0501234567', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
    );
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{0: array<string, mixed>, 1: array<string, array<string>>}
 */
function vivaSigned(array $payload, string $algo = 'sha256'): array
{
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $signature = hash_hmac($algo, $raw, 'viva-webhook-secret');

    $header = $algo === 'sha256' ? 'viva-signature-256' : 'viva-signature';

    return [$payload + ['_raw' => $raw], [$header => [$signature]]];
}

it('resolves the viva driver by name', function () {
    expect(Paykit::gateway('viva'))->toBeInstanceOf(VivaGateway::class)
        ->and(Paykit::gateway('viva')->name())->toBe('viva');
});

it('gets a token and creates a payment order the checkout page opens', function () {
    Http::fake([
        'accounts.vivapayments.com/connect/token' => Http::response($this->fixture('viva/token.json'), 200),
        'api.vivapayments.com/checkout/v2/orders' => Http::response($this->fixture('viva/order-created.json'), 200),
    ]);

    $session = Paykit::gateway('viva')->createPayment(vivaRequest());

    expect($session->gateway)->toBe('viva')
        ->and($session->intentionId)->toBe('2271655739472609')
        ->and($session->checkoutUrl)->toBe('https://www.vivapayments.com/web/checkout?ref=2271655739472609');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://accounts.vivapayments.com/connect/token'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('viva-client-id:viva-client-secret'))
        && $request['grant_type'] === 'client_credentials');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.vivapayments.com/checkout/v2/orders'
        && $request->hasHeader('Authorization', 'Bearer eyJhbGciOiJSUzI1NiIsImtpZCI6IjEifQ.viva-demo-token.signature')
        && $request['amount'] === 9500
        && $request['sourceCode'] === '8362'
        && $request['customerTrns'] === 'Order ORDER-6112'
        && $request['email'] === 'ahmed@example.com'
        && $request['fullName'] === 'Ahmed Elbanby'
        && $request['requestLang'] === 'en-GB');
});

it('demands the payment source code', function () {
    config()->set('paykit.drivers.viva.source_code', null);

    Paykit::gateway('viva')->createPayment(vivaRequest());
})->throws(ConfigurationException::class);

it('verifies a signed payment notification and reads it as paid', function () {
    [$payload, $headers] = vivaSigned($this->fixture('viva/payment-created.json'));

    $event = Paykit::gateway('viva')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->gateway)->toBe('viva')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('997ab1e3-e6ce-45c9-970d-4d902f27ce71')
        ->and($event->orderId)->toBe('2271655739472609')
        ->and($event->amount?->toMinor())->toBe(9500)
        ->and($event->amount?->currency)->toBe('EUR');
});

it('accepts the sha1 header when the sha256 one is absent', function () {
    [$payload, $headers] = vivaSigned($this->fixture('viva/payment-created.json'), 'sha1');

    expect(Paykit::gateway('viva')->verifyAndParseWebhook($payload, [], $headers)->status)
        ->toBe(PaymentStatus::Succeeded);
});

it('rejects a notification with the wrong signature', function () {
    [$payload] = vivaSigned($this->fixture('viva/payment-created.json'));

    expect(fn () => Paykit::gateway('viva')->verifyAndParseWebhook($payload, [], ['viva-signature-256' => [hash_hmac('sha256', 'something else', 'viva-webhook-secret')]]))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a notification with no signature at all', function () {
    [$payload] = vivaSigned($this->fixture('viva/payment-created.json'));

    expect(fn () => Paykit::gateway('viva')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);
});

it('refuses a body it cannot see the raw bytes of', function () {
    expect(fn () => Paykit::gateway('viva')->verifyAndParseWebhook($this->fixture('viva/payment-created.json'), [], ['viva-signature-256' => ['anything']]))
        ->toThrow(InvalidWebhookException::class);
});

it('maps a failed payment event to failed', function () {
    [$payload, $headers] = vivaSigned($this->fixture('viva/payment-failed.json'));

    $event = Paykit::gateway('viva')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->success)->toBeFalse();
});

it('refuses an event id it does not understand', function () {
    $payload = $this->fixture('viva/payment-created.json');
    $payload['EventTypeId'] = 1799;

    [$signed, $headers] = vivaSigned($payload);

    Paykit::gateway('viva')->verifyAndParseWebhook($signed, [], $headers);
})->throws(InvalidWebhookException::class);

it('refuses an event whose status contradicts the transaction', function () {
    $payload = $this->fixture('viva/payment-created.json');
    $payload['EventData']['StatusId'] = 'E';

    [$signed, $headers] = vivaSigned($payload);

    Paykit::gateway('viva')->verifyAndParseWebhook($signed, [], $headers);
})->throws(InvalidWebhookException::class);

it('refuses a status id outside the documented set', function () {
    $payload = $this->fixture('viva/payment-created.json');
    $payload['EventData']['StatusId'] = 'Z';

    [$signed, $headers] = vivaSigned($payload);

    Paykit::gateway('viva')->verifyAndParseWebhook($signed, [], $headers);
})->throws(InvalidWebhookException::class);

it('surfaces a viva error instead of inventing an order', function () {
    Http::fake([
        'accounts.vivapayments.com/connect/token' => Http::response($this->fixture('viva/token.json'), 200),
        'api.vivapayments.com/checkout/v2/orders' => Http::response(['error' => 'invalid_source'], 400),
    ]);

    Paykit::gateway('viva')->createPayment(vivaRequest());
})->throws(GatewayException::class);

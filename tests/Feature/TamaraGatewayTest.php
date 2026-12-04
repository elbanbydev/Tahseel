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
use Tahseel\Gateways\Tamara\TamaraGateway;

function tamaraRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'order-1001',
        amount: Money::minor(30000, 'SAR'),
        customer: new Customer(firstName: 'Mona', lastName: 'Lisa', phone: '566027755', email: 'mona@example.com'),
        description: 'Lego City 8601',
    );
}

function tamaraBase64(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/**
 * @param  array<string, mixed>  $claims
 */
function tamaraToken(array $claims = [], string $secret = 'tamara-notification-token'): string
{
    $header = tamaraBase64((string) json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
    $payload = tamaraBase64((string) json_encode($claims + ['iss' => 'Tamara', 'iat' => time(), 'exp' => time() + 300]));
    $signature = tamaraBase64(hash_hmac('sha256', $header.'.'.$payload, $secret, true));

    return $header.'.'.$payload.'.'.$signature;
}

/**
 * @return array<string, array<string>>
 */
function tamaraHeaders(string $token): array
{
    return ['Authorization' => ['Bearer '.$token]];
}

it('resolves the tamara driver by name', function () {
    expect(Tahseel::gateway('tamara'))->toBeInstanceOf(TamaraGateway::class)
        ->and(Tahseel::gateway('tamara')->name())->toBe('tamara');
});

it('creates a checkout session and returns its url', function () {
    Http::fake([
        'api-sandbox.tamara.co/checkout' => Http::response($this->fixture('tamara/checkout-created.json'), 200),
    ]);

    $session = Tahseel::gateway('tamara')->createPayment(tamaraRequest());

    expect($session->gateway)->toBe('tamara')
        ->and($session->intentionId)->toBe('4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3')
        ->and($session->checkoutUrl)->toContain('https://checkout.tamara.co/checkout/');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-sandbox.tamara.co/checkout'
        && $request->hasHeader('Authorization', 'Bearer tamara-api-token')
        && $request['order_reference_id'] === 'order-1001'
        && $request['country_code'] === 'SA'
        && $request['locale'] === 'en_US'
        && $request['total_amount']['amount'] === 300.0
        && $request['total_amount']['currency'] === 'SAR'
        && $request['consumer']['phone_number'] === '566027755'
        && $request['items'][0]['total_amount']['currency'] === 'SAR'
        && $request['merchant_url']['success'] === 'https://example.test/checkout/done'
        && $request['risk_assessment']['total_order_count'] === 3);
});

it('demands the country code', function () {
    config()->set('tahseel.drivers.tamara.country_code', null);

    Tahseel::gateway('tamara')->createPayment(tamaraRequest());
})->throws(ConfigurationException::class);

it('treats an approved order as pending, because approved is not paid', function () {
    $event = Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-approved.json'),
        [],
        tamaraHeaders(tamaraToken()),
    );

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse()
        ->and($event->transactionId)->toBe('4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3')
        ->and($event->reference)->toBe('order-1001');
});

it('treats an authorised order as paid', function () {
    $event = Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-authorised.json'),
        [],
        tamaraHeaders(tamaraToken()),
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue();
});

it('reads a refund notification and its amount', function () {
    $event = Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-refunded.json'),
        [],
        tamaraHeaders(tamaraToken()),
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->amount?->toMinor())->toBe(30000)
        ->and($event->amount?->currency)->toBe('SAR');
});

it('accepts the token from the query parameter too', function () {
    $event = Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-approved.json'),
        ['tamaraToken' => tamaraToken()],
    );

    expect($event->status)->toBe(PaymentStatus::Pending);
});

it('rejects a token signed with the wrong secret', function () {
    Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-approved.json'),
        [],
        tamaraHeaders(tamaraToken([], 'some-other-secret')),
    );
})->throws(InvalidSignatureException::class);

it('rejects a notification with no token at all', function () {
    Tahseel::gateway('tamara')->verifyAndParseWebhook($this->fixture('tamara/webhook-approved.json'));
})->throws(InvalidSignatureException::class);

it('refuses an algorithm other than the one Tamara documents', function () {
    $header = tamaraBase64((string) json_encode(['typ' => 'JWT', 'alg' => 'RS256']));
    $payload = tamaraBase64((string) json_encode(['iss' => 'Tamara', 'exp' => time() + 300]));
    $token = $header.'.'.$payload.'.'.tamaraBase64('signature');

    Tahseel::gateway('tamara')->verifyAndParseWebhook($this->fixture('tamara/webhook-approved.json'), [], tamaraHeaders($token));
})->throws(InvalidWebhookException::class);

it('rejects an expired token', function () {
    Tahseel::gateway('tamara')->verifyAndParseWebhook(
        $this->fixture('tamara/webhook-approved.json'),
        [],
        tamaraHeaders(tamaraToken(['exp' => time() - 4000])),
    );
})->throws(InvalidSignatureException::class);

it('refuses an event type outside the documented set', function () {
    $payload = $this->fixture('tamara/webhook-approved.json');
    $payload['event_type'] = 'order_shipped';

    Tahseel::gateway('tamara')->verifyAndParseWebhook($payload, [], tamaraHeaders(tamaraToken()));
})->throws(InvalidWebhookException::class);

it('authorises an approved order', function () {
    Http::fake([
        'api-sandbox.tamara.co/orders/*/authorise' => Http::response($this->fixture('tamara/authorise-response.json'), 200),
    ]);

    $result = Tahseel::gateway('tamara')->authorise('4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3');

    expect($result->operation)->toBe('authorise')
        ->and($result->status)->toBe(PaymentStatus::Succeeded);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-sandbox.tamara.co/orders/4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3/authorise'
        && $request->method() === 'POST');
});

it('refunds with the amount, reference and comment Tamara requires', function () {
    Http::fake([
        'api-sandbox.tamara.co/payments/simplified-refund/*' => Http::response($this->fixture('tamara/refund-response.json'), 200),
    ]);

    $result = Tahseel::gateway('tamara')->refund(new RefundRequest(
        orderId: '4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3',
        amount: Money::minor(30000, 'SAR'),
        reason: 'Returned the lego',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/payments/simplified-refund/4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3')
        && $request['total_amount']['amount'] === 300.0
        && $request['total_amount']['currency'] === 'SAR'
        && is_string($request['merchant_refund_id'])
        && $request['comment'] === 'Returned the lego');
});

it('refuses a refund without an amount, because Tamara has no amount-less full refund', function () {
    Tahseel::gateway('tamara')->refund(new RefundRequest(orderId: '4fdb781f-5e13-4ae2-9dc6-3ee49e3878a3'));
})->throws(InvalidPaymentRequestException::class);

it('surfaces a tamara error instead of inventing a session', function () {
    Http::fake([
        'api-sandbox.tamara.co/checkout' => Http::response(['message' => 'Invalid Phone Number'], 400),
    ]);

    Tahseel::gateway('tamara')->createPayment(tamaraRequest());
})->throws(GatewayException::class);

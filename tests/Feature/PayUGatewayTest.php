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
use Tahseel\Gateways\PayU\PayUGateway;

function payuRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::minor(9500, 'PLN'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '654111654', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
    );
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{0: array<string, mixed>, 1: array<string, array<string>>}
 */
function payuSigned(array $payload): array
{
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $signature = md5($raw.'payu-second-key');

    return [
        $payload + ['_raw' => $raw],
        ['OpenPayu-Signature' => ['sender=checkout;signature='.$signature.';algorithm=MD5;content=DOCUMENT']],
    ];
}

it('resolves the payu driver by name', function () {
    expect(Tahseel::gateway('payu'))->toBeInstanceOf(PayUGateway::class)
        ->and(Tahseel::gateway('payu')->name())->toBe('payu');
});

it('gets a token and creates an order the buyer is redirected to', function () {
    Http::fake([
        'secure.payu.com/pl/standard/user/oauth/authorize' => Http::response($this->fixture('payu/token.json'), 200),
        'secure.payu.com/api/v2_1/orders' => Http::response($this->fixture('payu/order-created.json'), 200),
    ]);

    $session = Tahseel::gateway('payu')->createPayment(payuRequest());

    expect($session->gateway)->toBe('payu')
        ->and($session->intentionId)->toBe('LDLW5N7MF4140324GUEST000P01')
        ->and($session->checkoutUrl)->toContain('https://secure.payu.com/pay/?orderId=');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://secure.payu.com/pl/standard/user/oauth/authorize'
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === '460718');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://secure.payu.com/api/v2_1/orders'
        && $request->hasHeader('Authorization', 'Bearer 3e5cac39-7e38-4139-8fd6-30adc06a61bd')
        && $request['merchantPosId'] === '145227'
        && $request['totalAmount'] === '9500'
        && $request['currencyCode'] === 'PLN'
        && $request['extOrderId'] === 'ORDER-6112'
        && $request['notifyUrl'] === 'https://example.test/tahseel/webhooks/payu'
        && $request['continueUrl'] === 'https://example.test/checkout/done'
        && $request['buyer']['email'] === 'ahmed@example.com'
        && $request['products'][0]['unitPrice'] === '9500');
});

it('demands the point of sale id', function () {
    config()->set('tahseel.drivers.payu.pos_id', null);

    Tahseel::gateway('payu')->createPayment(payuRequest());
})->throws(ConfigurationException::class);

it('verifies a signed notification and reads it as paid', function () {
    [$payload, $headers] = payuSigned($this->fixture('payu/notification-completed.json'));

    $event = Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->gateway)->toBe('payu')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('LDLW5N7MF4140324GUEST000P01')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount?->toMinor())->toBe(9500)
        ->and($event->amount?->currency)->toBe('PLN');
});

it('rejects a notification with the wrong signature', function () {
    [$payload] = payuSigned($this->fixture('payu/notification-completed.json'));

    expect(fn () => Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], ['OpenPayu-Signature' => ['sender=checkout;signature=deadbeef;algorithm=MD5;content=DOCUMENT']]))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a notification with no signature header', function () {
    [$payload] = payuSigned($this->fixture('payu/notification-completed.json'));

    expect(fn () => Tahseel::gateway('payu')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);
});

it('refuses a body it cannot see the raw bytes of', function () {
    expect(fn () => Tahseel::gateway('payu')->verifyAndParseWebhook($this->fixture('payu/notification-completed.json'), [], ['OpenPayu-Signature' => ['sender=checkout;signature=x;algorithm=MD5;content=DOCUMENT']]))
        ->toThrow(InvalidWebhookException::class);
});

it('refuses a signature algorithm it has not been grounded in', function () {
    [$payload] = payuSigned($this->fixture('payu/notification-completed.json'));

    Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], ['OpenPayu-Signature' => ['sender=checkout;signature=abc;algorithm=SHA-256;content=DOCUMENT']]);
})->throws(InvalidWebhookException::class);

it('maps a canceled order to failed', function () {
    $notification = $this->fixture('payu/notification-completed.json');
    $notification['order']['status'] = 'CANCELED';

    [$payload, $headers] = payuSigned($notification);

    expect(Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], $headers)->status)->toBe(PaymentStatus::Failed);
});

it('reports a waiting order as pending', function () {
    $notification = $this->fixture('payu/notification-completed.json');
    $notification['order']['status'] = 'WAITING_FOR_CONFIRMATION';

    [$payload, $headers] = payuSigned($notification);

    $event = Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue();
});

it('refuses an order status outside the documented set', function () {
    $notification = $this->fixture('payu/notification-completed.json');
    $notification['order']['status'] = 'SETTLED';

    [$payload, $headers] = payuSigned($notification);

    Tahseel::gateway('payu')->verifyAndParseWebhook($payload, [], $headers);
})->throws(InvalidWebhookException::class);

it('refunds an order in the lowest currency unit', function () {
    Http::fake([
        'secure.payu.com/pl/standard/user/oauth/authorize' => Http::response($this->fixture('payu/token.json'), 200),
        'secure.payu.com/api/v2_1/orders/*/refunds' => Http::response($this->fixture('payu/refund-response.json'), 200),
    ]);

    $result = Tahseel::gateway('payu')->refund(new RefundRequest(
        orderId: 'LDLW5N7MF4140324GUEST000P01',
        amount: Money::minor(9500, 'PLN'),
        reason: 'Returned the shoes',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->orderId)->toBe('LDLW5N7MF4140324GUEST000P01');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://secure.payu.com/api/v2_1/orders/LDLW5N7MF4140324GUEST000P01/refunds'
        && $request['refund']['amount'] === '9500'
        && $request['refund']['description'] === 'Returned the shoes');
});

it('sends no amount for a full refund, as PayU documents', function () {
    Http::fake([
        'secure.payu.com/pl/standard/user/oauth/authorize' => Http::response($this->fixture('payu/token.json'), 200),
        'secure.payu.com/api/v2_1/orders/*/refunds' => Http::response($this->fixture('payu/refund-response.json'), 200),
    ]);

    Tahseel::gateway('payu')->refund(new RefundRequest(orderId: 'LDLW5N7MF4140324GUEST000P01'));

    Http::assertSent(fn (Request $request): bool => ! isset($request['refund']['amount']));
});

it('demands the payu order id for a refund', function () {
    Tahseel::gateway('payu')->refund(new RefundRequest(orderId: '   ', amount: Money::minor(1, 'PLN')));
})->throws(InvalidPaymentRequestException::class);

it('surfaces a payu error instead of inventing an order', function () {
    Http::fake([
        'secure.payu.com/pl/standard/user/oauth/authorize' => Http::response($this->fixture('payu/token.json'), 200),
        'secure.payu.com/api/v2_1/orders' => Http::response(['status' => ['statusCode' => 'ERROR_VALUE_INVALID']], 400),
    ]);

    Tahseel::gateway('payu')->createPayment(payuRequest());
})->throws(GatewayException::class);

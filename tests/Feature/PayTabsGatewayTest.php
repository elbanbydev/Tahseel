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
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\PayTabs\PayTabsGateway;

const PAYTABS_SERVER_KEY = 'SGJNZ96JLG-JDMKHGRWT9-RWRK2KJNRJ';

function payTabsRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::of('500', 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01000000000', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        notificationUrl: $overrides['notificationUrl'] ?? null,
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
    );
}

/**
 * The documented callback signature: hex HMAC-SHA-256 of the whole raw
 * body, keyed by the profile's Server Key.
 *
 * @param  array<string, mixed>  $payload
 * @return array{0: string, 1: array<string, string>}
 */
function payTabsSign(array $payload, string $key = PAYTABS_SERVER_KEY): array
{
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);

    return [$raw, ['Signature' => hash_hmac('sha256', $raw, $key)]];
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function payTabsPayload(array $payload): array
{
    return $payload;
}

it('resolves the paytabs driver by name', function () {
    expect(Tahseel::gateway('paytabs'))->toBeInstanceOf(PayTabsGateway::class)
        ->and(Tahseel::gateway('paytabs')->name())->toBe('paytabs');
});

it('creates a hosted payment page and returns its url', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/request' => Http::response($this->fixture('paytabs/payment-created.json'), 200),
    ]);

    $session = Tahseel::gateway('paytabs')->createPayment(payTabsRequest());

    expect($session->gateway)->toBe('paytabs')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->intentionId)->toBe('TST2231901382893')
        ->and($session->checkoutUrl)->toBe('https://secure-egypt.paytabs.com/payment/page/59801A2682E4BE2CF1C51795B97FF7075AC8939FC94067FFE7D46BD2');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://secure-egypt.paytabs.com/payment/request'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', PAYTABS_SERVER_KEY)
            && $request['profile_id'] === 987654
            && $request['tran_type'] === 'sale'
            && $request['tran_class'] === 'ecom'
            && $request['cart_id'] === 'ORDER-6112'
            && $request['cart_currency'] === 'EGP'
            && $request['cart_amount'] === 500
            && $request['cart_description'] === 'Order ORDER-6112'
            && $request['callback'] === 'https://example.test/tahseel/webhooks/paytabs'
            && $request['return'] === 'https://example.test/checkout/done';
    });
});

it('sends major units, keeping the minor part in a decimal string', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/request' => Http::response($this->fixture('paytabs/payment-created.json'), 200),
    ]);

    Tahseel::gateway('paytabs')->createPayment(payTabsRequest(['amount' => Money::of('199.99', 'EGP')]));

    Http::assertSent(fn (Request $request): bool => $request['cart_amount'] === '199.99');
});

it('uses the request urls over the configured ones', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/request' => Http::response($this->fixture('paytabs/payment-created.json'), 200),
    ]);

    Tahseel::gateway('paytabs')->createPayment(payTabsRequest([
        'notificationUrl' => 'https://example.test/hooks/orders',
        'redirectionUrl' => 'https://example.test/orders/6112',
    ]));

    Http::assertSent(fn (Request $request): bool => $request['callback'] === 'https://example.test/hooks/orders'
        && $request['return'] === 'https://example.test/orders/6112');
});

it('demands a profile id and a server key', function () {
    config()->set('tahseel.drivers.paytabs.server_key', null);

    Tahseel::gateway('paytabs')->createPayment(payTabsRequest());
})->throws(ConfigurationException::class);

it('parses the documented authorised callback', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->gateway)->toBe('paytabs')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->pending)->toBeFalse()
        ->and($event->transactionId)->toBe('TST2231901382893')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount->toMinor())->toBe(50000)
        ->and($event->amount->currency)->toBe('EGP')
        ->and($event->createdAt)->toBe('2022-11-15T19:04:19Z');
});

it('rejects a callback whose body changed after signing', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    [$raw, $headers] = payTabsSign($payload);

    // The signature covers the bytes that arrived, so an attacker who edits
    // the amount after signing is caught.
    $tampered = str_replace('"cart_amount":"500.00"', '"cart_amount":"1.00"', $raw);

    expect($tampered)->not->toBe($raw);

    expect(fn () => Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $tampered], [], $headers))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a callback with no signature header', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');

    expect(fn () => Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => '{}']))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a callback with no raw body to hash', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    [, $headers] = payTabsSign($payload);

    expect(fn () => Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload, [], $headers))
        ->toThrow(InvalidSignatureException::class);
});

it('demands a server key for webhooks', function () {
    config()->set('tahseel.drivers.paytabs.server_key', null);

    $payload = $this->fixture('paytabs/callback-authorised.json');
    [$raw, $headers] = payTabsSign($payload);

    Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);
})->throws(ConfigurationException::class);

it('never treats an anti-fraud hold as paid', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    $payload['payment_result']['response_status'] = 'H';
    $payload['payment_result']['response_code'] = '601';
    $payload['payment_result']['response_message'] = 'On Hold';
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->success)->toBeFalse()
        ->and($event->pending)->toBeTrue();
});

it('never treats a pending cash payment as paid', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    $payload['payment_result']['response_status'] = 'P';
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->status)->toBe(PaymentStatus::Pending);
});

it('maps the documented failure statuses to failed', function (string $code) {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    $payload['payment_result']['response_status'] = $code;
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->status)->toBe(PaymentStatus::Failed);
})->with(['E', 'D', 'X']);

it('maps a voided callback to voided', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    $payload['tran_type'] = 'Void';
    $payload['payment_result']['response_status'] = 'V';
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->status)->toBe(PaymentStatus::Voided)
        ->and($event->voided)->toBeTrue();
});

it('refuses a status outside the documented set', function () {
    $payload = $this->fixture('paytabs/callback-authorised.json');
    $payload['payment_result']['response_status'] = 'C';
    [$raw, $headers] = payTabsSign($payload);

    Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);
})->throws(InvalidWebhookException::class);

it('maps a refund callback to refunded', function () {
    $payload = $this->fixture('paytabs/refund-authorised.json');
    [$raw, $headers] = payTabsSign($payload);

    $event = Tahseel::gateway('paytabs')->verifyAndParseWebhook($payload + ['_raw' => $raw], [], $headers);

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('TST2111100150559');
});

it('refunds with the documented required amount', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/request' => Http::response($this->fixture('paytabs/refund-authorised.json'), 200),
    ]);

    $result = Tahseel::gateway('paytabs')->refund(new RefundRequest(
        transactionId: 'TST2231901382893',
        amount: Money::of('500', 'EGP'),
        orderId: 'ORDER-6112',
        reason: 'Product out of stock',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('TST2111100150559')
        ->and($result->amount?->toMinor())->toBe(50000);

    Http::assertSent(fn (Request $request): bool => $request['tran_type'] === 'refund'
        && $request['tran_ref'] === 'TST2231901382893'
        && $request['cart_id'] === 'ORDER-6112'
        && $request['cart_currency'] === 'EGP'
        && $request['cart_amount'] === 500
        && $request['cart_description'] === 'Product out of stock');
});

it('reports a pending manual refund as pending', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/request' => Http::response($this->fixture('paytabs/refund-pending.json'), 200),
    ]);

    $result = Tahseel::gateway('paytabs')->refund(new RefundRequest(
        transactionId: 'TST2231901382893',
        amount: Money::of('500', 'EGP'),
    ));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->pending())->toBeTrue();
});

it('demands an explicit amount for a refund', function () {
    Tahseel::gateway('paytabs')->refund(new RefundRequest(transactionId: 'TST2231901382893'));
})->throws(InvalidPaymentRequestException::class);

it('demands the original tran_ref for a refund', function () {
    Tahseel::gateway('paytabs')->refund(new RefundRequest(orderId: 'ORDER-6112', amount: Money::of('1', 'EGP')));
})->throws(InvalidPaymentRequestException::class);

it('reads a transaction through the documented query endpoint', function () {
    Http::fake([
        'secure-egypt.paytabs.com/payment/query' => Http::response($this->fixture('paytabs/transaction-query.json'), 200),
    ]);

    $result = Tahseel::gateway('paytabs')->fetchPaymentStatus('TST2231901382893');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('TST2231901382893')
        ->and($result->orderId)->toBe('ORDER-6112')
        ->and($result->amount->currency)->toBe('EGP');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://secure-egypt.paytabs.com/payment/query'
        && $request['profile_id'] === 987654
        && $request['tran_ref'] === 'TST2231901382893');
});

it('verifies the docs return-url signature vector', function () {
    // From PayTabs' "How to verify the response received from PayTabs"
    // article: the sample server key, the sample form post, and the hex the
    // docs say it must produce.
    $post = [
        'acquirerMessage' => '',
        'acquirerRRN' => '',
        'cartId' => 'cart_11111',
        'customerEmail' => 'email@domain.com',
        'respCode' => 'G84718',
        'respMessage' => 'Authorised',
        'respStatus' => 'A',
        'token' => '',
        'tranRef' => 'TST2215201242166',
        'signature' => '7a181a32c768621eb6966107752ee70205a01f1c4403a3d13c0ff604f591f988',
    ];

    expect(Tahseel::gateway('paytabs')->verifyReturnSignature($post))->toBeTrue();
});

it('rejects a return post whose fields changed', function () {
    // Same vector, one field changed: the hex no longer matches.
    $post = [
        'cartId' => 'cart_11111',
        'customerEmail' => 'email@domain.com',
        'respCode' => 'G84718',
        'respMessage' => 'Authorised',
        'respStatus' => 'D',
        'tranRef' => 'TST2215201242166',
        'signature' => '7a181a32c768621eb6966107752ee70205a01f1c4403a3d13c0ff604f591f988',
    ];

    expect(Tahseel::gateway('paytabs')->verifyReturnSignature($post))->toBeFalse();
});

it('accepts a return post with the empty fields dropped', function () {
    // The documented recipe drops empty fields before hashing, so a post
    // that never carried them signs the same way.
    $post = [
        'cartId' => 'cart_11111',
        'customerEmail' => 'email@domain.com',
        'respCode' => 'G84718',
        'respMessage' => 'Authorised',
        'respStatus' => 'A',
        'tranRef' => 'TST2215201242166',
        'signature' => '7a181a32c768621eb6966107752ee70205a01f1c4403a3d13c0ff604f591f988',
    ];

    expect(Tahseel::gateway('paytabs')->verifyReturnSignature($post))->toBeTrue();
});

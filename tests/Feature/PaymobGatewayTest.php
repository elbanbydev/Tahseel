<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Contracts\Gateway;
use Tahseel\Data\Customer;
use Tahseel\Data\LineItem;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Paymob\PaymobGateway;

function paymobCustomer(): Customer
{
    return new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '+201070645696',
        email: 'ahmed@example.com',
        city: 'Zagazig',
        state: 'Sharqia',
    );
}

function paymobRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::minor(25000),
        customer: paymobCustomer(),
        items: [new LineItem('Pro plan', Money::minor(25000))],
        extras: ['customer_id' => '42'],
    );
}

it('resolves the paymob driver by name', function () {
    expect(Tahseel::gateway())->toBeInstanceOf(PaymobGateway::class)
        ->and(Tahseel::gateway()->name())->toBe('paymob');
});

it('creates an intention and returns where to send the payer', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/intention-created.json'), 201),
    ]);

    $session = Tahseel::createPayment(paymobRequest());

    expect($session->gateway)->toBe('paymob')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('3456789')
        ->and($session->orderId)->toBe('987654321')
        ->and($session->clientSecret)->toBe('csk_test_7f1c2b9a4d6e8f0a1b2c3d4e5f60718293')
        ->and($session->checkoutUrl)->toBe(
            'https://eg.checkout.paymob.com/?publicKey=pk_test_abc123&clientSecret=csk_test_7f1c2b9a4d6e8f0a1b2c3d4e5f60718293'
        );

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://accept.paymob.com/v1/intention/'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Token sk_test_abc123')
            && $request['amount'] === 25000
            && $request['currency'] === 'EGP'
            && $request['payment_methods'] === [5123456]
            && $request['special_reference'] === 'ORDER-1042'
            && $request['billing_data']['phone_number'] === '+201070645696'
            && $request['billing_data']['country'] === 'EGY'
            && $request['billing_data']['street'] === 'NA'
            && $request['items'][0]['name'] === 'Pro plan'
            && $request['items'][0]['amount'] === 25000
            && $request['extras'] === ['customer_id' => '42']
            && $request['notification_url'] === 'https://example.test/tahseel/webhooks/paymob'
            && $request['redirection_url'] === 'https://example.test/checkout/done';
    });
});

it('falls back to a single line item built from the reference', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/intention-created.json'), 201),
    ]);

    $request = new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999),
        customer: paymobCustomer(),
    );

    Tahseel::createPayment($request);

    Http::assertSent(fn (Request $request) => $request['items'] === [[
        'name' => 'ORDER-1043',
        'amount' => 1999,
        'quantity' => 1,
    ]]);
});

it('turns a Paymob rejection into a GatewayException that keeps the body', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response([
            'detail' => 'Integration ID/Name does not exist in our system .',
        ], 404),
    ]);

    try {
        Tahseel::createPayment(paymobRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(404)
            ->and($exception->gateway)->toBe('paymob')
            ->and($exception->getMessage())->toContain('Integration ID/Name does not exist')
            ->and($exception->response)->toHaveKey('detail');
    }
});

it('refuses to run without credentials instead of calling Paymob', function () {
    config()->set('tahseel.drivers.paymob.secret_key', null);
    Http::fake();

    expect(fn () => Tahseel::createPayment(paymobRequest()))
        ->toThrow(ConfigurationException::class);

    Http::assertNothingSent();
});

it('reuses the session for a repeated idempotency key', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/intention-created.json'), 201),
    ]);

    $request = paymobRequest()->withIdempotencyKey('order-1042-attempt-1');

    $first = Tahseel::createPayment($request);
    $second = Tahseel::createPayment($request);

    expect($second->clientSecret)->toBe($first->clientSecret);
    Http::assertSentCount(1);
});

it('creates a new intention when the idempotency key changes', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/intention-created.json'), 201),
    ]);

    Tahseel::createPayment(paymobRequest()->withIdempotencyKey('attempt-1'));
    Tahseel::createPayment(paymobRequest()->withIdempotencyKey('attempt-2'));

    Http::assertSentCount(2);
});

it('verifies and normalises a processed transaction callback', function () {
    $gateway = Tahseel::gateway();

    expect($gateway)->toBeInstanceOf(Gateway::class);

    $event = $gateway->verifyAndParseWebhook(
        $this->fixture('paymob/transaction-processed.json'),
        ['hmac' => 'c7568e679d1dccf2fd87553bbddee5825462335012bedf1817449e863efb96a45f8b3614474541f86972e172a6dd91367c81a1230f0c047cadd90b36036fc0f0'],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('192036465')
        ->and($event->orderId)->toBe('217503754')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('EGP')
        ->and($event->pan)->toBe('2346')
        ->and($event->createdAt)->toBe('2026-11-30T00:05:44.592345');
});

it('rejects a callback whose signature does not match', function () {
    Tahseel::gateway()->verifyAndParseWebhook(
        $this->fixture('paymob/transaction-processed.json'),
        ['hmac' => str_repeat('a', 128)],
    );
})->throws(InvalidSignatureException::class);

it('rejects a callback with no signature at all', function () {
    Tahseel::gateway()->verifyAndParseWebhook($this->fixture('paymob/transaction-processed.json'));
})->throws(InvalidSignatureException::class);

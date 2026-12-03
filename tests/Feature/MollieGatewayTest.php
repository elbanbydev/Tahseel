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
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Mollie\MollieGateway;

function mollieRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-5112',
        amount: Money::of('850.50', 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678', email: 'ahmed@example.com'),
        description: $overrides['description'] ?? 'Order ORDER-5112',
    );
}

it('resolves the mollie driver by name', function () {
    expect(Tahseel::gateway('mollie'))->toBeInstanceOf(MollieGateway::class)
        ->and(Tahseel::gateway('mollie')->name())->toBe('mollie');
});

it('creates a payment and returns the hosted checkout link', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/payment-created.json'), 201),
    ]);

    $session = Tahseel::gateway('mollie')->createPayment(mollieRequest());

    expect($session->gateway)->toBe('mollie')
        ->and($session->reference)->toBe('ORDER-5112')
        ->and($session->intentionId)->toBe('tr_7UhSN1zuXS')
        ->and($session->checkoutUrl)->toBe('https://www.mollie.com/checkout/select-method/7UhSN1zuXS');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.mollie.com/v2/payments'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test_mollie_api_key')
            && $request['amount']['value'] === '850.50'
            && $request['amount']['currency'] === 'EUR'
            && $request['description'] === 'Order ORDER-5112'
            && $request['redirectUrl'] === 'https://example.test/checkout/done'
            && $request['webhookUrl'] === 'https://example.test/webhooks/mollie'
            && $request['metadata']['reference'] === 'ORDER-5112';
    });
});

it('sends major units as a 2-decimal string, the documented convention', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/payment-created.json'), 201),
    ]);

    Tahseel::gateway('mollie')->createPayment(new PaymentRequest(
        reference: 'ORDER-5113',
        amount: Money::minor(1999, 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount']['value'] === '19.99');
});

it('demands a redirect url', function () {
    config()->set('tahseel.drivers.mollie.redirect_url', null);

    Tahseel::gateway('mollie')->createPayment(new PaymentRequest(
        reference: 'ORDER-5114',
        amount: Money::of('10', 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678'),
    ));
})->throws(InvalidPaymentRequestException::class);

it('demands an api key', function () {
    config()->set('tahseel.drivers.mollie.api_key', null);

    Tahseel::gateway('mollie')->createPayment(mollieRequest());
})->throws(ConfigurationException::class);

it('fetches a payment and maps paid to succeeded', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/payment-paid.json'), 200),
    ]);

    $result = Tahseel::gateway('mollie')->fetchPaymentStatus('tr_7UhSN1zuXS');

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('tr_7UhSN1zuXS')
        ->and($result->orderId)->toBe('ORDER-5112')
        ->and($result->amount->toMinor())->toBe(85050)
        ->and($result->amount->currency)->toBe('EUR');
});

it('maps the documented payment statuses', function (string $status, PaymentStatus $expected) {
    Http::fake([
        'api.mollie.com/*' => Http::response(array_merge($this->fixture('mollie/payment-paid.json'), ['status' => $status]), 200),
    ]);

    expect(Tahseel::gateway('mollie')->fetchPaymentStatus('tr_7UhSN1zuXS')->status)->toBe($expected);
})->with([
    ['paid', PaymentStatus::Succeeded],
    ['open', PaymentStatus::Pending],
    ['pending', PaymentStatus::Pending],
    ['authorized', PaymentStatus::Pending],
    ['canceled', PaymentStatus::Failed],
    ['expired', PaymentStatus::Failed],
    ['failed', PaymentStatus::Failed],
]);

it('refuses an empty payment id on fetch', function () {
    Tahseel::gateway('mollie')->fetchPaymentStatus('   ');
})->throws(InvalidPaymentRequestException::class);

it('parses the unsigned webhook by fetching the payment, the documented model', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/payment-paid.json'), 200),
    ]);

    // The real webhook POST is form-encoded "id=tr_..." - nothing else.
    $event = Tahseel::gateway('mollie')->verifyAndParseWebhook(['id' => 'tr_7UhSN1zuXS']);

    expect($event->gateway)->toBe('mollie')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('tr_7UhSN1zuXS')
        ->and($event->reference)->toBe('ORDER-5112')
        ->and($event->amount->toMinor())->toBe(85050);

    // The status never rode in the webhook: it came from the
    // authenticated fetch.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.mollie.com/v2/payments/tr_7UhSN1zuXS'
        && $request->hasHeader('Authorization', 'Bearer test_mollie_api_key'));
});

it('maps an expired payment from the webhook to failed', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/payment-expired.json'), 200),
    ]);

    $event = Tahseel::gateway('mollie')->verifyAndParseWebhook(['id' => 'tr_7UhSN1zuXS']);

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->success)->toBeFalse()
        ->and($event->pending)->toBeFalse();
});

it('refuses a webhook without an id', function () {
    Tahseel::gateway('mollie')->verifyAndParseWebhook(['something' => 'else']);
})->throws(GatewayException::class);

it('refuses a webhook id that is not a Mollie payment id', function () {
    Http::fake();

    Tahseel::gateway('mollie')->verifyAndParseWebhook(['id' => 'sk_live_abc123']);

    Http::assertNothingSent();
})->throws(GatewayException::class);

it('refunds a partial amount and reports the refund status', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/refund-processing.json'), 201),
    ]);

    $result = Tahseel::gateway('mollie')->refund(new RefundRequest(
        transactionId: 'tr_7UhSN1zuXS',
        amount: Money::of('100.00', 'EUR'),
        orderId: 'ORDER-5112',
    ));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('re_4qqhO89gsT');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.mollie.com/v2/payments/tr_7UhSN1zuXS/refunds'
        && $request['amount']['value'] === '100.00'
        && $request['amount']['currency'] === 'EUR');
});

it('maps a refunded refund to refunded', function () {
    Http::fake([
        'api.mollie.com/*' => Http::response($this->fixture('mollie/refund-refunded.json'), 201),
    ]);

    $result = Tahseel::gateway('mollie')->refund(new RefundRequest(
        transactionId: 'tr_7UhSN1zuXS',
        amount: Money::of('850.50', 'EUR'),
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded);
});

it('fetches the payment amount for a full refund, since the amount is required', function () {
    Http::fake(fn (Request $request) => str_contains($request->url(), '/refunds')
        ? Http::response($this->fixture('mollie/refund-refunded.json'), 201)
        : Http::response($this->fixture('mollie/payment-paid.json'), 200));

    $result = Tahseel::gateway('mollie')->refund(new RefundRequest(
        transactionId: 'tr_7UhSN1zuXS',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/refunds')
        && $request['amount']['value'] === '850.50'
        && $request['amount']['currency'] === 'EUR');
});

it('demands a transaction id for a refund', function () {
    Tahseel::gateway('mollie')->refund(new RefundRequest(transactionId: null));
})->throws(InvalidPaymentRequestException::class);

<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Paykit\Data\Customer;
use Paykit\Data\Money;
use Paykit\Data\PaymentRequest;
use Paykit\Exceptions\ConfigurationException;
use Paykit\Exceptions\InvalidPaymentRequestException;
use Paykit\Exceptions\UnsupportedOperationException;
use Paykit\Facades\Paykit;
use Paykit\Models\ManualPayment;

uses(RefreshDatabase::class);

function manualRequest(string $reference = 'ORDER-1042', string $amount = '250.00', ?string $method = null): PaymentRequest
{
    $request = PaymentRequest::make($reference, Money::of($amount, 'EGP'), new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '01070645696',
        email: 'ahmed@example.com',
    ));

    return $method === null ? $request : $request->withMethod($method);
}

it('opens a manual payment and hands back a reference the customer can quote', function () {
    $session = Paykit::createPayment(manualRequest(), 'manual');

    expect($session->gateway)->toBe('manual')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->paymentReference)->toStartWith('MAN-')
        ->and($session->checkoutUrl)->toBeNull()
        ->and($session->raw['account'])->toBe('01000000000')
        ->and($session->raw['amount'])->toBe('250.00 EGP')
        ->and((string) $session->raw['instructions'])->toContain((string) $session->paymentReference);

    $payment = ManualPayment::query()->sole();

    expect($payment->amount_minor)->toBe(25000)
        ->and($payment->currency)->toBe('EGP')
        ->and($payment->status->value)->toBe('pending')
        ->and($payment->merchant_reference)->toBe('ORDER-1042')
        ->and($payment->expires_at)->not->toBeNull();
});

it('uses the method the request asks for', function () {
    $session = Paykit::createPayment(manualRequest(method: 'instapay'), 'manual');

    expect($session->raw['method'])->toBe('instapay')
        ->and($session->raw['account'])->toBe('merchant@instapay');
});

it('refuses a method it does not know', function () {
    Paykit::createPayment(manualRequest(method: 'bitcoin'), 'manual');
})->throws(InvalidPaymentRequestException::class);

it('refuses to open a payment when the method has no account configured', function () {
    config()->set('paykit.drivers.manual.methods.vodafone_cash.account', null);

    Paykit::createPayment(manualRequest(), 'manual');
})->throws(ConfigurationException::class);

it('has no webhook to verify', function () {
    Paykit::gateway('manual')->verifyAndParseWebhook([]);
})->throws(UnsupportedOperationException::class);

it('gives every payment its own reference', function () {
    $first = Paykit::createPayment(manualRequest('ORDER-1'), 'manual');
    $second = Paykit::createPayment(manualRequest('ORDER-2'), 'manual');

    expect($first->paymentReference)->not->toBe($second->paymentReference);
});

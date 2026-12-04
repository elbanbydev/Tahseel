<?php

declare(strict_types=1);

use Paykit\Data\Customer;
use Paykit\Data\Money;
use Paykit\Data\PaymentRequest;
use Paykit\Data\RefundRequest;
use Paykit\Exceptions\InvalidWebhookException;
use Paykit\Facades\Paykit;
use Paykit\Gateways\Paymob\PaymobGateway;
use PHPUnit\Framework\AssertionFailedError;

it('records created payments and answers with a clearly fake session', function () {
    $fake = Paykit::fake();

    $session = Paykit::createPayment(PaymentRequest::make('ORDER-77', Money::of('250.00', 'EGP'), new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '01000000000',
    )), 'paymob');

    expect($session->gateway)->toBe('paymob')
        ->and($session->reference)->toBe('ORDER-77')
        ->and($session->checkoutUrl)->toContain('paykit.fake');

    $fake->assertCreated('paymob');
    $fake->assertCreated('paymob', fn (PaymentRequest $r): bool => $r->reference === 'ORDER-77' && $r->amount->toMinor() === 25000);
});

it('fails the assertion when nothing was created', function () {
    $fake = Paykit::fake();

    $fake->assertNothingCreated();

    Paykit::createPayment(PaymentRequest::make('ORDER-1', Money::of('10.00', 'EGP'), new Customer(firstName: 'A', lastName: 'B', phone: '01000000000')), 'kashier');

    expect(fn () => $fake->assertNothingCreated())->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertCreated('fawry'))->toThrow(AssertionFailedError::class);
});

it('records refunds, voids and captures without any credentials', function () {
    $fake = Paykit::fake();

    $result = Paykit::refund(new RefundRequest(transactionId: 'txn-1'), 'paymob');

    expect($result->succeeded())->toBeTrue()
        ->and($result->operation)->toBe('refund');

    $fake->assertRefunded('paymob', fn (RefundRequest $r): bool => $r->transactionId === 'txn-1');
});

it('refuses to parse webhooks, pointing at real fixtures instead', function () {
    Paykit::fake();

    Paykit::verifyAndParseWebhook(['any' => 'payload'], [], [], 'paymob');
})->throws(InvalidWebhookException::class, 'only the real driver can verify');

it('still resolves the real drivers when no fake is installed', function () {
    expect(Paykit::gateway('paymob'))->toBeInstanceOf(PaymobGateway::class);
});

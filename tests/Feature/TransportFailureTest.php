<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\RefundRequest;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Facades\Tahseel;

function paymobPaymentRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-2001',
        amount: Money::of('250.00', 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696'),
    );
}

it('turns a connection failure into an exception that says the outcome is unknown', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds'));

    try {
        Tahseel::gateway('paymob')->createPayment(paymobPaymentRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->gateway)->toBe('paymob')
            ->and($exception->operation)->toBe('create intention')
            ->and($exception->getMessage())->toContain('did not get an answer from the gateway')
            ->and($exception->getMessage())->toContain('may or may not have been processed');
    }
});

it('says the same for a refund, where a retry could refund twice', function () {
    Http::fake(fn () => throw new ConnectionException('Connection reset by peer'));

    try {
        Tahseel::refund(RefundRequest::forTransaction('555123456'), 'paymob');
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->operation)->toBe('refund')
            ->and($exception->getMessage())->toContain('check the gateway dashboard before retrying');
    }
});

it('does the same for the other drivers', function () {
    Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

    foreach (['kashier', 'fawry', 'geidea'] as $driver) {
        try {
            Tahseel::gateway($driver)->createPayment(paymobPaymentRequest());
            $this->fail('Expected a GatewayException for '.$driver);
        } catch (GatewayException $exception) {
            expect($exception->gateway)->toBe($driver)
                ->and($exception->getMessage())->toContain('did not get an answer from the gateway');
        }
    }
});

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
use Tahseel\Gateways\MyFatoorah\MyFatoorahGateway;
use Tahseel\Gateways\MyFatoorah\MyFatoorahSignature;

// Both values come from an independent HMAC-SHA-256/base64 implementation,
// not from the class under test, so a wrong recipe fails loudly here.
const MYFATOORAH_PAYMENT_SIGNATURE = 'FOdZLXMaX1DAiDa3V7xQFLWMFPtJev30pBmgrtd51wQ=';
const MYFATOORAH_REFUND_SIGNATURE = 'dAIgqBaw9t72PhjkUUum99w3YT3NZJUCUznbhhnbO5o=';

function myfatoorahRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'KWD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+96599000001', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

it('resolves the myfatoorah driver by name', function () {
    expect(Tahseel::gateway('myfatoorah'))->toBeInstanceOf(MyFatoorahGateway::class)
        ->and(Tahseel::gateway('myfatoorah')->name())->toBe('myfatoorah');
});

it('creates an invoice link and returns its url', function () {
    Http::fake([
        'apitest.myfatoorah.com/*' => Http::response($this->fixture('myfatoorah/send-payment.json'), 200),
    ]);

    $session = Tahseel::gateway('myfatoorah')->createPayment(myfatoorahRequest());

    expect($session->gateway)->toBe('myfatoorah')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('123456')
        ->and($session->checkoutUrl)->toContain('PayInvoice/Checkout');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://apitest.myfatoorah.com/v2/SendPayment'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-api-key')
            && $request['NotificationOption'] === 'LNK'
            && (string) $request['InvoiceValue'] === '250'
            && $request['DisplayCurrencyIso'] === 'KWD'
            && $request['CustomerName'] === 'Ahmed Elbanby'
            && $request['CustomerEmail'] === 'ahmed@example.com'
            && $request['CustomerReference'] === 'ORDER-1042'
            && $request['UserDefinedField'] === 'ORDER-1042'
            && $request['Language'] === 'EN'
            && $request['CallBackUrl'] === 'https://example.test/checkout/done'
            && $request['WebhookUrl'] === 'https://example.test/tahseel/webhooks/myfatoorah';
    });
});

it('treats a 200 envelope with IsSuccess false as a gateway failure', function () {
    Http::fake([
        'apitest.myfatoorah.com/*' => Http::response([
            'IsSuccess' => false,
            'Message' => 'Invalid API key',
            'ValidationErrors' => null,
            'Data' => null,
        ], 200),
    ]);

    try {
        Tahseel::gateway('myfatoorah')->createPayment(myfatoorahRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->gateway)->toBe('myfatoorah')
            ->and($exception->getMessage())->toContain('Invalid API key');
    }
});

it('refuses to run without an api key', function () {
    config()->set('tahseel.drivers.myfatoorah.api_key', null);

    expect(fn () => Tahseel::gateway('myfatoorah')->createPayment(myfatoorahRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies and normalises a signed payment webhook', function () {
    $event = Tahseel::gateway('myfatoorah')->verifyAndParseWebhook(
        $this->fixture('myfatoorah/webhook-pay.json'),
        [],
        ['myfatoorah-signature' => MYFATOORAH_PAYMENT_SIGNATURE],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('070727123456781234')
        ->and($event->orderId)->toBe('123456')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('KWD')
        ->and($event->createdAt)->toBe('2026-12-03T14:05:22.1000000Z');
});

it('accepts the signature header whatever its case or shape', function () {
    $event = Tahseel::gateway('myfatoorah')->verifyAndParseWebhook(
        $this->fixture('myfatoorah/webhook-pay.json'),
        [],
        ['MyFatoorah-Signature' => [MYFATOORAH_PAYMENT_SIGNATURE]],
    );

    expect($event->isSuccessful())->toBeTrue();
});

it('normalises a three-decimal KWD amount from the signed payload', function () {
    $payload = $this->fixture('myfatoorah/webhook-pay.json');
    $payload['Data']['Amount']['ValueInBaseCurrency'] = '250.000';

    // The signature covers the raw JSON value, so re-sign with it, then the
    // Money amount is normalised to hundredths (the package's two-decimal type).
    $signed = MyFatoorahSignature::sign(
        MyFatoorahSignature::paymentStatusString($payload['Data']),
        'test-webhook-secret',
    );

    $event = Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($payload, [], ['myfatoorah-signature' => $signed]);

    expect($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('KWD');
});

it('rejects a payment webhook with a bad or missing signature', function () {
    $gateway = Tahseel::gateway('myfatoorah');

    expect(fn () => $gateway->verifyAndParseWebhook($this->fixture('myfatoorah/webhook-pay.json'), [], ['myfatoorah-signature' => 'forged']))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook($this->fixture('myfatoorah/webhook-pay.json'), [], []))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a payment webhook whose signed fields were tampered with', function () {
    $payload = $this->fixture('myfatoorah/webhook-pay.json');
    $payload['Data']['Transaction']['Status'] = 'FAILED';

    expect(fn () => Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($payload, [], ['myfatoorah-signature' => MYFATOORAH_PAYMENT_SIGNATURE]))
        ->toThrow(InvalidSignatureException::class);
});

it('maps a failed transaction status to a failed payment', function () {
    $payload = $this->fixture('myfatoorah/webhook-pay.json');
    $payload['Data']['Transaction']['Status'] = 'FAILED';
    $payload['Data']['Invoice']['Status'] = 'PENDING';

    $signed = MyFatoorahSignature::sign(
        MyFatoorahSignature::paymentStatusString($payload['Data']),
        'test-webhook-secret',
    );

    $event = Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($payload, [], ['myfatoorah-signature' => $signed]);

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->isSuccessful())->toBeFalse();
});

it('refuses a transaction status it does not know instead of guessing', function () {
    $payload = $this->fixture('myfatoorah/webhook-pay.json');
    $payload['Data']['Transaction']['Status'] = 'SOMETHING_NEW';

    $signed = MyFatoorahSignature::sign(
        MyFatoorahSignature::paymentStatusString($payload['Data']),
        'test-webhook-secret',
    );

    expect(fn () => Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($payload, [], ['myfatoorah-signature' => $signed]))
        ->toThrow(InvalidWebhookException::class);
});

it('verifies and normalises a signed refund webhook', function () {
    $event = Tahseel::gateway('myfatoorah')->verifyAndParseWebhook(
        $this->fixture('myfatoorah/webhook-refund.json'),
        [],
        ['myfatoorah-signature' => MYFATOORAH_REFUND_SIGNATURE],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('refund-98765')
        ->and($event->orderId)->toBe('123456')
        ->and($event->amount->minor)->toBe(25000);
});

it('refuses an event code it does not handle', function () {
    $payload = $this->fixture('myfatoorah/webhook-pay.json');
    $payload['Event']['Code'] = 9;

    expect(fn () => Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($payload, [], ['myfatoorah-signature' => 'irrelevant']))
        ->toThrow(InvalidWebhookException::class);
});

it('requests a refund against the payment id and reports it pending', function () {
    Http::fake([
        'apitest.myfatoorah.com/*' => Http::response($this->fixture('myfatoorah/refund.json'), 200),
    ]);

    $result = Tahseel::gateway('myfatoorah')->refund(new RefundRequest(
        transactionId: '070727123456781234',
        orderId: '123456',
        amount: Money::of('250.00', 'KWD'),
        reason: 'Customer asked for a refund',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('98765');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://apitest.myfatoorah.com/v2/MakeRefund'
            && $request['KeyType'] === 'PaymentId'
            && $request['Key'] === '070727123456781234'
            && (string) $request['Amount'] === '250'
            && $request['RefundChargeOnCustomer'] === false
            && $request['Comment'] === 'Customer asked for a refund';
    });
});

it('falls back to the invoice id when a refund has no payment id', function () {
    Http::fake([
        'apitest.myfatoorah.com/*' => Http::response($this->fixture('myfatoorah/refund.json'), 200),
    ]);

    Tahseel::gateway('myfatoorah')->refund(new RefundRequest(orderId: '123456', amount: Money::of('250.00', 'KWD')));

    Http::assertSent(fn (Request $request): bool => $request['KeyType'] === 'InvoiceId' && $request['Key'] === '123456');
});

it('requires a payment or invoice id for any refund', function () {
    expect(fn () => Tahseel::gateway('myfatoorah')->refund(new RefundRequest(amount: Money::of('250.00', 'KWD'))))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('demands a webhook secret before parsing webhooks', function () {
    config()->set('tahseel.drivers.myfatoorah.webhook_secret', null);

    expect(fn () => Tahseel::gateway('myfatoorah')->verifyAndParseWebhook($this->fixture('myfatoorah/webhook-pay.json'), [], []))
        ->toThrow(ConfigurationException::class);
});

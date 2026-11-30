<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Contracts\Gateway;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\UnsupportedOperationException;
use Tahseel\Facades\Tahseel;

const PAYMOB_TEST_TRANSACTION = '555123456';

it('refunds a Paymob transaction in full', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/refund.json'), 200),
    ]);

    $result = Tahseel::refund(RefundRequest::forTransaction(PAYMOB_TEST_TRANSACTION), 'paymob');

    expect($result->gateway)->toBe('paymob')
        ->and($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->succeeded())->toBeTrue()
        ->and($result->transactionId)->toBe('555123457')
        ->and($result->orderId)->toBe('987654321')
        ->and($result->amount?->minor)->toBe(25000)
        ->and($result->amount?->currency)->toBe('EGP');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://accept.paymob.com/api/acceptance/void_refund/refund'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Token sk_test_abc123')
        && $request['transaction_id'] === 555123456
        && ! isset($request['amount_cents'])
        && ! isset($request['auth_token']));
});

it('sends the amount of a partial Paymob refund in piastres', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/refund.json'), 200),
    ]);

    Tahseel::refund(RefundRequest::forTransaction(PAYMOB_TEST_TRANSACTION, Money::of('100.00')), 'paymob');

    Http::assertSent(fn (Request $request): bool => $request['amount_cents'] === 10000);
});

it('voids a Paymob transaction', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/void.json'), 200),
    ]);

    $result = Tahseel::void(VoidRequest::forTransaction(PAYMOB_TEST_TRANSACTION), 'paymob');

    expect($result->operation)->toBe('void')
        ->and($result->status)->toBe(PaymentStatus::Succeeded);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://accept.paymob.com/api/acceptance/void_refund/void'
        && $request['transaction_id'] === 555123456
        && ! isset($request['amount_cents']));
});

it('mints a Paymob auth token when an API key is configured', function () {
    config()->set('tahseel.drivers.paymob.api_key', 'api-key-123');

    Http::fake([
        'accept.paymob.com/api/auth/tokens' => Http::response(['token' => 'auth-token-1'], 200),
        'accept.paymob.com/*' => Http::response($this->fixture('paymob/refund.json'), 200),
    ]);

    Tahseel::refund(RefundRequest::forTransaction(PAYMOB_TEST_TRANSACTION), 'paymob');

    Http::assertSentCount(2);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/acceptance/void_refund/refund')
        && ($request['auth_token'] ?? null) === 'auth-token-1');
});

it('refuses a Paymob refund without a numeric transaction id', function () {
    Tahseel::refund(RefundRequest::forTransaction('ORDER-1042'), 'paymob');
})->throws(InvalidPaymentRequestException::class);

it('refunds a Kashier order on the FEP host', function () {
    Http::fake([
        'fep.kashier.io/*' => Http::response($this->fixture('kashier/refund.json'), 200),
    ]);

    $result = Tahseel::refund(
        RefundRequest::forOrder('9ad06b17-755b-4e21-9774-aff3e2726ac9', Money::of('100.00'), 'customer asked'),
        'kashier',
    );

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('TX-REFUND-88001')
        ->and($result->orderId)->toBe('9ad06b17-755b-4e21-9774-aff3e2726ac9');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://fep.kashier.io/v3/orders/9ad06b17-755b-4e21-9774-aff3e2726ac9'
            && $request->method() === 'PUT'
            && $request->hasHeader('Authorization', 'ksk_test_secret_123')
            && $request['apiOperation'] === 'REFUND'
            && $request['reason'] === 'customer asked'
            && (float) $request['transaction']['amount'] === 100.0;
    });
});

it('voids a Kashier order against the transaction it targets', function () {
    Http::fake([
        'fep.kashier.io/*' => Http::response($this->fixture('kashier/refund.json'), 200),
    ]);

    $result = Tahseel::void(
        new VoidRequest(orderId: '9ad06b17-755b-4e21-9774-aff3e2726ac9', transactionId: 'TX-249893963'),
        'kashier',
    );

    expect($result->operation)->toBe('void');

    Http::assertSent(fn (Request $request): bool => $request['apiOperation'] === 'VOID'
        && $request['transaction']['targetTransactionId'] === 'TX-249893963');
});

it('refuses a Kashier refund without an order id', function () {
    Tahseel::refund(new RefundRequest(transactionId: 'TX-249893963'), 'kashier');
})->throws(InvalidPaymentRequestException::class);

it('refunds a Fawry reference number with the documented signature', function () {
    Http::fake([
        'atfawry.fawrystaging.com/*' => Http::response($this->fixture('fawry/refund.json'), 200),
    ]);

    $result = Tahseel::refund(
        RefundRequest::forOrder('773421563', Money::of('362.50'), 'Item not as described'),
        'fawry',
    );

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->orderId)->toBe('773421563')
        ->and($result->amount?->minor)->toBe(36250);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://atfawry.fawrystaging.com/ECommerceWeb/Fawry/payments/refund'
        && $request['merchantCode'] === '1tSa6uxz2nTwlaAmt38enA=='
        && $request['referenceNumber'] === '773421563'
        && $request['refundAmount'] === '362.50'
        && $request['reason'] === 'Item not as described'
        && $request['signature'] === 'eb4bfdd01dabcfd67dd49469fb678bb0a184ab65c5bf4d21a7384f5faf54dab4');
});

it('refuses a Fawry refund without an amount', function () {
    Tahseel::refund(RefundRequest::forOrder('773421563'), 'fawry');
})->throws(InvalidPaymentRequestException::class);

it('cancels an unpaid Fawry order through void', function () {
    Http::fake([
        'atfawry.fawrystaging.com/*' => Http::response('', 200),
    ]);

    $result = Tahseel::void(VoidRequest::forOrder('773421563'), 'fawry');

    expect($result->operation)->toBe('void')
        ->and($result->status)->toBe(PaymentStatus::Succeeded);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://atfawry.fawrystaging.com/ECommerceWeb/api/orders/cancel-unpaid-order'
        && $request['orderRefNo'] === '773421563'
        && $request['merchantAccount'] === '1tSa6uxz2nTwlaAmt38enA=='
        && $request['lang'] === 'en-gb'
        && $request['signature'] === '93888887db4d9b8b0aa331cf1a600a81cc542fd554ab4651c013e68b459845f4');
});

it('refunds a Geidea order with the documented signature', function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 02:25:00'));

    Http::fake([
        'api.merchant.geidea.net/*' => Http::response($this->fixture('geidea/refund.json'), 200),
    ]);

    $result = Tahseel::refund(
        RefundRequest::forOrder('8473d501-35e0-46ca-f36f-08dbcbcad032', Money::of('250.00')),
        'geidea',
    );

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->orderId)->toBe('8473d501-35e0-46ca-f36f-08dbcbcad032')
        ->and($result->amount?->minor)->toBe(25000);

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.merchant.geidea.net/pgw/api/v2/direct/refund'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('pk_test_geidea_public:geidea_api_password'))
            && $request['orderId'] === '8473d501-35e0-46ca-f36f-08dbcbcad032'
            && (float) $request['refundAmount'] === 250.0
            && $request['timestamp'] === '11/30/2026 2:25:00 AM'
            && $request['signature'] === 'Fl9X+Syqvz+RQQ/MRtxXknkeXXJ8+RF4iM2N5nXAH7k='
            && $request['callbackUrl'] === 'https://example.test/tahseel/webhooks/geidea';
    });
});

it('refuses a Geidea refund without an amount', function () {
    Tahseel::refund(RefundRequest::forOrder('8473d501-35e0-46ca-f36f-08dbcbcad032'), 'geidea');
})->throws(InvalidPaymentRequestException::class);

it('does not claim Geidea voids', function () {
    Tahseel::void(VoidRequest::forOrder('8473d501-35e0-46ca-f36f-08dbcbcad032'), 'geidea');
})->throws(UnsupportedOperationException::class);

it('refuses a refund on a driver that does not support it', function () {
    Tahseel::extend('plain', fn (): Gateway => new class implements Gateway
    {
        public function name(): string
        {
            return 'plain';
        }

        public function createPayment(PaymentRequest $request): PaymentSession
        {
            throw new RuntimeException('not used');
        }

        public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
        {
            throw new RuntimeException('not used');
        }
    });

    Tahseel::refund(RefundRequest::forTransaction('1'), 'plain');
})->throws(UnsupportedOperationException::class);

<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\Customer;
use Tahseel\Data\LineItem;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Geidea\GeideaGateway;
use Tahseel\Gateways\Geidea\GeideaSignature;

function geideaRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696', email: 'ahmed@example.com'),
        items: [new LineItem('Pro plan', Money::of('250.00'))],
        description: 'Pro plan',
        extras: ['customer_id' => '42'],
    );
}

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 02:25:00'));
});

it('resolves the geidea driver by name', function () {
    expect(Tahseel::gateway('geidea'))->toBeInstanceOf(GeideaGateway::class)
        ->and(Tahseel::gateway('geidea')->name())->toBe('geidea');
});

it('creates a checkout session and returns the hosted checkout url', function () {
    Http::fake([
        'api.merchant.geidea.net/*' => Http::response($this->fixture('geidea/session-created.json'), 200),
    ]);

    $session = Tahseel::gateway('geidea')->createPayment(geideaRequest());

    expect($session->gateway)->toBe('geidea')
        ->and($session->intentionId)->toBe('0b02b503-fbf8-49dd-cdec-08dcdb056790')
        ->and($session->checkoutUrl)->toBe('https://www.merchant.geidea.net/hpp/checkout/?0b02b503-fbf8-49dd-cdec-08dcdb056790')
        ->and($session->expiresAt)->toBe('2026-11-30T02:40:00.0000000Z');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.merchant.geidea.net/payment-intent/api/v2/direct/session'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('pk_test_geidea_public:geidea_api_password'))
            && $request['amount'] === '250.00'
            && $request['currency'] === 'EGP'
            && $request['timestamp'] === '2026/11/30 02:25:00'
            && $request['merchantReferenceId'] === 'ORDER-1042'
            && $request['signature'] === '6hQPC7TNd8OZtv3FXgSjSAN9x+wY1ZUTuTp4L9uvuII='
            && $request['callbackUrl'] === 'https://example.test/tahseel/webhooks/geidea'
            && $request['returnUrl'] === 'https://example.test/checkout/done'
            && $request['paymentOperation'] === 'Pay'
            && $request['language'] === 'en'
            && $request['customer'] === [
                'firstName' => 'Ahmed',
                'lastName' => 'Elbanby',
                'phoneNumber' => '1070645696',
                'phonecountrycode' => '+20',
                'email' => 'ahmed@example.com',
            ]
            && $request['order']['description'] === 'Pro plan'
            && $request['order']['items'] === [[
                'merchantItemId' => 'Pro plan',
                'name' => 'Pro plan',
                'description' => 'Pro plan',
                'count' => 1,
                'price' => 250.0,
            ]];
    });
});

it('keeps the decimal amount exact for whole and fractional amounts', function () {
    Http::fake([
        'api.merchant.geidea.net/*' => Http::response($this->fixture('geidea/session-created.json'), 200),
    ]);

    Tahseel::gateway('geidea')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '19.99');
});

it('turns a Geidea rejection into a GatewayException', function () {
    Http::fake([
        'api.merchant.geidea.net/*' => Http::response(['responseMessage' => 'Invalid credentials'], 401),
    ]);

    try {
        Tahseel::gateway('geidea')->createPayment(geideaRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(401)
            ->and($exception->gateway)->toBe('geidea')
            ->and($exception->getMessage())->toContain('Invalid credentials');
    }
});

it('rejects a session response whose response code is not 000', function () {
    Http::fake([
        'api.merchant.geidea.net/*' => Http::response([
            'responseCode' => '102',
            'detailedResponseCode' => '102',
            'detailedResponseMessage' => 'Invalid signature',
        ], 200),
    ]);

    Tahseel::gateway('geidea')->createPayment(geideaRequest());
})->throws(GatewayException::class);

it('refuses to run without Geidea credentials', function () {
    config()->set('tahseel.drivers.geidea.api_password', null);

    expect(fn () => Tahseel::gateway('geidea')->createPayment(geideaRequest()))
        ->toThrow(ConfigurationException::class);
});

it('refuses to run without a callback url, which Geidea requires', function () {
    config()->set('tahseel.drivers.geidea.callback_url', null);

    expect(fn () => Tahseel::gateway('geidea')->createPayment(geideaRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies and normalises a signed success callback', function () {
    $event = Tahseel::gateway('geidea')->verifyAndParseWebhook($this->fixture('geidea/callback-success.json'));

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('3f1c9a52-7d1e-4d9a-b0b4-08dbcbc853ca')
        ->and($event->orderId)->toBe('8473d501-35e0-46ca-f36f-08dbcbcad032')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('EGP')
        ->and($event->createdAt)->toBe('2026-11-30T02:25:00.0000000');
});

it('treats a success status with a failing response code as failed', function () {
    $payload = $this->fixture('geidea/callback-success.json');
    $payload['order']['responseCode'] = '102';

    $event = Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->isSuccessful())->toBeFalse();
});

it('rejects a callback with a bad signature', function () {
    $payload = $this->fixture('geidea/callback-success.json');
    $payload['order']['amount'] = 1;

    Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);
})->throws(InvalidSignatureException::class);

it('rejects a callback without a signature', function () {
    $payload = $this->fixture('geidea/callback-success.json');
    unset($payload['signature']);

    Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);
})->throws(InvalidSignatureException::class);

it('rejects a callback event it does not handle', function () {
    $payload = $this->fixture('geidea/callback-success.json');
    $payload['order']['status'] = 'SomethingElse';
    $payload['signature'] = GeideaSignature::callback($payload['order'], 'geidea_api_password');

    Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);
})->throws(InvalidWebhookException::class);

it('accepts a geidea callback through the endpoint', function () {
    $this->postJson('/tahseel/webhooks/geidea', $this->fixture('geidea/callback-success.json'))
        ->assertOk()
        ->assertJson(['status' => 'ok']);
});

<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Kashier\KashierGateway;

const KASHIER_WEBHOOK_HMAC = '69174e8af16273a043897d1913cbe19f965a18f3b0a14a7371c2e8fcf84ea2b6';

function kashierRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696', email: 'ahmed@example.com'),
        description: 'Pro plan',
        extras: ['customer_id' => '42'],
    );
}

it('resolves the kashier driver by name', function () {
    expect(Tahseel::gateway('kashier'))->toBeInstanceOf(KashierGateway::class)
        ->and(Tahseel::gateway('kashier')->name())->toBe('kashier');
});

it('creates a hosted session and returns its url', function () {
    Http::fake([
        'api.kashier.io/*' => Http::response($this->fixture('kashier/session-created.json'), 200),
    ]);

    $session = Tahseel::gateway('kashier')->createPayment(kashierRequest());

    expect($session->gateway)->toBe('kashier')
        ->and($session->intentionId)->toBe('9ad06b17-755b-4e21-9774-aff3e2726ac9')
        ->and($session->checkoutUrl)->toBe('https://payments.kashier.io/session/9ad06b17-755b-4e21-9774-aff3e2726ac9?mode=test')
        ->and($session->clientSecret)->toBeNull();

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.kashier.io/v3/payment/sessions'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'ksk_test_secret_123')
            && $request->hasHeader('api-key', 'pk_test_kashier_api_key')
            && $request['merchantId'] === 'MID-TEST-001'
            && $request['amount'] === '250.00'
            && $request['currency'] === 'EGP'
            && $request['order'] === 'ORDER-1042'
            && $request['type'] === 'one-time'
            && $request['allowedMethods'] === 'card,wallet'
            && $request['enable3DS'] === true
            && $request['merchantRedirect'] === 'https://example.test/checkout/done'
            && $request['serverWebhook'] === 'https://example.test/tahseel/webhooks/kashier'
            && $request['customer'] === ['reference' => 'ORDER-1042', 'email' => 'ahmed@example.com']
            && $request['metaData'] === ['customer_id' => '42']
            && $request['description'] === 'Pro plan';
    });
});

it('keeps the decimal amount exact for whole and fractional amounts', function () {
    Http::fake([
        'api.kashier.io/*' => Http::response($this->fixture('kashier/session-created.json'), 200),
    ]);

    Tahseel::gateway('kashier')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '19.99');
});

it('turns a Kashier rejection into a GatewayException', function () {
    Http::fake([
        'api.kashier.io/*' => Http::response(['message' => 'Invalid secret key'], 401),
    ]);

    try {
        Tahseel::gateway('kashier')->createPayment(kashierRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(401)
            ->and($exception->gateway)->toBe('kashier')
            ->and($exception->getMessage())->toContain('Invalid secret key');
    }
});

it('refuses to run without Kashier credentials', function () {
    config()->set('tahseel.drivers.kashier.api_key', null);

    expect(fn () => Tahseel::gateway('kashier')->createPayment(kashierRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies and normalises a signed pay webhook', function () {
    $event = Tahseel::gateway('kashier')->verifyAndParseWebhook(
        $this->fixture('kashier/webhook-pay.json'),
        [],
        ['x-kashier-signature' => [KASHIER_WEBHOOK_HMAC]],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('TX-249893963')
        ->and($event->orderId)->toBe('9ad06b17-755b-4e21-9774-aff3e2726ac9')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('EGP');
});

it('rejects a webhook with a bad signature', function () {
    Tahseel::gateway('kashier')->verifyAndParseWebhook(
        $this->fixture('kashier/webhook-pay.json'),
        [],
        ['x-kashier-signature' => str_repeat('a', 64)],
    );
})->throws(InvalidSignatureException::class);

it('rejects a webhook with no signature header', function () {
    Tahseel::gateway('kashier')->verifyAndParseWebhook($this->fixture('kashier/webhook-pay.json'));
})->throws(InvalidSignatureException::class);

it('rejects a webhook event it does not handle', function () {
    $payload = $this->fixture('kashier/webhook-pay.json');
    $payload['event'] = 'refund';

    Tahseel::gateway('kashier')->verifyAndParseWebhook($payload, [], ['x-kashier-signature' => KASHIER_WEBHOOK_HMAC]);
})->throws(InvalidWebhookException::class);

it('accepts a kashier webhook through the endpoint', function () {
    $this->postJson('/tahseel/webhooks/kashier?mode=test', $this->fixture('kashier/webhook-pay.json'), [
        'x-kashier-signature' => KASHIER_WEBHOOK_HMAC,
    ])->assertOk()->assertJson(['status' => 'ok']);
});

it('refuses to call kashier without a redirect URL, which its sandbox requires', function () {
    Http::fake();
    config()->set('tahseel.drivers.kashier.redirection_url', null);

    $request = new PaymentRequest(
        reference: 'ORDER-1',
        amount: Money::of('10.00', 'EGP'),
        customer: new Customer(firstName: 'A', lastName: 'B', phone: '01000000000', email: 'a@example.com'),
    );

    expect(fn () => Tahseel::gateway('kashier')->createPayment($request))
        ->toThrow(ConfigurationException::class, 'redirection URL');

    Http::assertNothingSent();
});

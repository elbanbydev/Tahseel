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
use Tahseel\Exceptions\UnsupportedOperationException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Fawry\FawryGateway;
use Tahseel\Gateways\Fawry\FawrySignature;

const FAWRY_CHARGE_SIG = '11d31c7dc3417c806a4d8fd7fe4aaf3b19b77fdd28fa8c89f49c0afd32a73f2e';
const FAWRY_NOTIFY_SIG = '35799c17b3a793f07272e6ac8e9663bbf55b991d8e52f482b80335d5502506fd';

function fawryRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'EGP'),
        customer: new Customer(
            firstName: 'Ahmed',
            lastName: 'Elbanby',
            phone: '01070645696',
            email: 'ahmed@example.com',
        ),
        items: [new LineItem('Pro plan', Money::of('250.00'), description: 'Pro plan')],
        description: 'Pro plan',
        extras: ['customer_profile_id' => '42'],
    );
}

it('resolves the fawry driver by name', function () {
    expect(Tahseel::gateway('fawry'))->toBeInstanceOf(FawryGateway::class)
        ->and(Tahseel::gateway('fawry')->name())->toBe('fawry');
});

it('creates a reference number the customer pays with at any Fawry outlet', function () {
    Http::fake([
        'atfawry.fawrystaging.com/*' => Http::response($this->fixture('fawry/charge-reference.json'), 200),
    ]);

    $session = Tahseel::gateway('fawry')->createPayment(fawryRequest());

    expect($session->gateway)->toBe('fawry')
        ->and($session->paymentReference)->toBe('9001234567')
        ->and($session->intentionId)->toBe('9001234567')
        ->and($session->checkoutUrl)->toBeNull()
        ->and($session->expiresAt)->toBe('1764550800000');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://atfawry.fawrystaging.com/ECommerceWeb/Fawry/payments/charge'
            && $request->method() === 'POST'
            && $request['merchantCode'] === '1tSa6uxz2nTwlaAmt38enA=='
            && $request['merchantRefNum'] === 'ORDER-1042'
            && $request['paymentMethod'] === 'PayAtFawry'
            && $request['amount'] === '250.00'
            && $request['currencyCode'] === 'EGP'
            && $request['language'] === 'en-gb'
            && $request['customerProfileId'] === '42'
            && $request['customerMobile'] === '01070645696'
            && $request['signature'] === FAWRY_CHARGE_SIG
            && $request['orderWebHookUrl'] === 'https://example.test/tahseel/webhooks/fawry'
            && $request['chargeItems'] === [[
                'itemId' => 'Pro plan',
                'description' => 'Pro plan',
                'price' => '250.00',
                'quantity' => 1,
            ]];
    });
});

it('leaves the signature valid when there is no customer profile id', function () {
    Http::fake([
        'atfawry.fawrystaging.com/*' => Http::response($this->fixture('fawry/charge-reference.json'), 200),
    ]);

    Tahseel::gateway('fawry')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'EGP'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '19.99'
        && ! isset($request['customerProfileId'])
        && $request['signature'] === FawrySignature::charge(
            '1tSa6uxz2nTwlaAmt38enA==',
            'ORDER-1043',
            null,
            'PayAtFawry',
            '19.99',
            '259af31fc2f74453b3a55739b21ae9ef',
        ));
});

it('refuses a payment method it does not implement instead of guessing', function () {
    Http::fake();

    expect(fn () => Tahseel::gateway('fawry')->createPayment(fawryRequest()->withMethod('card')))
        ->toThrow(UnsupportedOperationException::class);

    Http::assertNothingSent();
});

it('turns a Fawry rejection into a GatewayException', function () {
    Http::fake([
        'atfawry.fawrystaging.com/*' => Http::response(['statusDescription' => 'Invalid signature'], 400),
    ]);

    try {
        Tahseel::gateway('fawry')->createPayment(fawryRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(400)
            ->and($exception->gateway)->toBe('fawry')
            ->and($exception->getMessage())->toContain('Invalid signature');
    }
});

it('refuses to run without a Fawry secure key', function () {
    config()->set('tahseel.drivers.fawry.secure_key', null);

    expect(fn () => Tahseel::gateway('fawry')->createPayment(fawryRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies a paid notification', function () {
    $event = Tahseel::gateway('fawry')->verifyAndParseWebhook($this->fixture('fawry/notification-paid.json'));

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->transactionId)->toBe('9990076204');
});

it('maps an expired notification to a failure', function () {
    $payload = $this->fixture('fawry/notification-paid.json');
    $payload['orderStatus'] = 'EXPIRED';
    $payload['messageSignature'] = FawrySignature::notification($payload, '259af31fc2f74453b3a55739b21ae9ef');

    expect(Tahseel::gateway('fawry')->verifyAndParseWebhook($payload)->status)->toBe(PaymentStatus::Failed);
});

it('rejects a notification whose signature does not match', function () {
    $payload = $this->fixture('fawry/notification-paid.json');
    $payload['paymentAmount'] = 1.0;

    Tahseel::gateway('fawry')->verifyAndParseWebhook($payload);
})->throws(InvalidSignatureException::class);

it('accepts a form-encoded Fawry notification through the endpoint', function () {
    $this->post('/tahseel/webhooks/fawry', $this->fixture('fawry/notification-paid.json'))
        ->assertOk()
        ->assertJson(['status' => 'ok']);
});

it('rejects an unsigned Fawry notification at the endpoint', function () {
    $payload = $this->fixture('fawry/notification-paid.json');
    unset($payload['messageSignature']);

    $this->post('/tahseel/webhooks/fawry', $payload)->assertStatus(401);
});

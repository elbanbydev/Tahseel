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
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Telr\TelrGateway;

function telrRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::of('95.00', 'AED'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '0501234567', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
    );
}

/**
 * The documented advice hash: the secret key followed by the transaction
 * fields, colon-joined, in Telr's order, with missing values empty.
 *
 * @param  array<string, mixed>  $payload
 */
function telrSign(array $payload, string $secret = 'telr-secret-key'): string
{
    $fields = [
        'tran_store', 'tran_type', 'tran_class', 'tran_test', 'tran_ref',
        'tran_prevref', 'tran_firstref', 'tran_currency', 'tran_amount',
        'tran_cartid', 'tran_desc', 'tran_status', 'tran_authcode', 'tran_authmessage',
    ];

    $string = $secret;

    foreach ($fields as $field) {
        $value = $payload[$field] ?? '';
        $string .= ':'.(is_scalar($value) ? trim(rawurldecode((string) $value)) : '');
    }

    return sha1($string);
}

/**
 * @return array<string, mixed>
 */
function telrAdvice(string $status = 'A'): array
{
    return [
        'tran_store' => '1234',
        'tran_type' => 'sale',
        'tran_class' => 'ecom',
        'tran_test' => '1',
        'tran_ref' => 'TST-241210-123456',
        'tran_prevref' => 'TST-241210-123456',
        'tran_firstref' => 'TST-241210-123456',
        'tran_currency' => 'AED',
        'tran_amount' => '95.00',
        'tran_cartid' => 'ORDER-6112',
        'tran_desc' => 'Order ORDER-6112',
        'tran_status' => $status,
        'tran_authcode' => 'AUTH01',
        'tran_authmessage' => 'Authorised',
    ];
}

it('resolves the telr driver by name', function () {
    expect(Tahseel::gateway('telr'))->toBeInstanceOf(TelrGateway::class)
        ->and(Tahseel::gateway('telr')->name())->toBe('telr');
});

it('creates a hosted payment page and returns its url', function () {
    Http::fake([
        'secure.telr.com/gateway/order.json' => Http::response($this->fixture('telr/create-session.json'), 200),
    ]);

    $session = Tahseel::gateway('telr')->createPayment(telrRequest());

    expect($session->gateway)->toBe('telr')
        ->and($session->intentionId)->toBe('A08299C25E0644F309FE2DE42F292BE7D02298F807B3C1CE00C47DC88C9BA763')
        ->and($session->checkoutUrl)->toContain('https://secure.telr.com/gateway/process.html?o=');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://secure.telr.com/gateway/order.json'
        && $request['method'] === 'create'
        && $request['store'] === 1234
        && $request['authkey'] === 'mykey1234'
        && $request['order']['cartid'] === 'ORDER-6112'
        && $request['order']['amount'] === '95.00'
        && $request['order']['currency'] === 'AED'
        && $request['order']['test'] === '1'
        && $request['order']['trantype'] === 'sale'
        && $request['return']['authorised'] === 'https://example.test/checkout/done'
        && $request['return']['declined'] === 'https://example.test/checkout/declined'
        && $request['return']['cancelled'] === 'https://example.test/checkout/cancelled');
});

it('demands the store, the auth key and the return urls', function () {
    config()->set('tahseel.drivers.telr.auth_key', null);

    Tahseel::gateway('telr')->createPayment(telrRequest());
})->throws(ConfigurationException::class);

it('verifies a transaction advice and reports it as paid', function () {
    $payload = telrAdvice('A');
    $payload['tran_check'] = telrSign($payload);

    $event = Tahseel::gateway('telr')->verifyAndParseWebhook($payload);

    expect($event->gateway)->toBe('telr')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('TST-241210-123456')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount?->toMinor())->toBe(9500)
        ->and($event->amount?->currency)->toBe('AED');
});

it('rejects an advice with the wrong hash', function () {
    $payload = telrAdvice('A');
    $payload['tran_check'] = sha1('not-the-right-string');

    expect(fn () => Tahseel::gateway('telr')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects an advice with no hash at all', function () {
    expect(fn () => Tahseel::gateway('telr')->verifyAndParseWebhook(telrAdvice('A')))
        ->toThrow(InvalidSignatureException::class);
});

it('decodes percent-encoded values before hashing, as the docs say', function () {
    $payload = telrAdvice('A');
    $payload['tran_desc'] = 'Order%20ORDER-6112';
    $payload['tran_check'] = telrSign($payload);

    $event = Tahseel::gateway('telr')->verifyAndParseWebhook($payload);

    expect($event->status)->toBe(PaymentStatus::Succeeded);
});

it('treats a missing signed field as an empty value, as the docs say', function () {
    $payload = telrAdvice('A');
    unset($payload['tran_authmessage']);
    $payload['tran_check'] = telrSign($payload);

    $event = Tahseel::gateway('telr')->verifyAndParseWebhook($payload);

    expect($event->status)->toBe(PaymentStatus::Succeeded);
});

it('reports an authorised-but-held transaction as pending', function () {
    $payload = telrAdvice('H');
    $payload['tran_check'] = telrSign($payload);

    $event = Tahseel::gateway('telr')->verifyAndParseWebhook($payload);

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse();
});

it('maps a declined transaction to failed', function () {
    $payload = telrAdvice('D');
    $payload['tran_check'] = telrSign($payload);

    expect(Tahseel::gateway('telr')->verifyAndParseWebhook($payload)->status)->toBe(PaymentStatus::Failed);
});

it('refuses a transaction status outside the documented set', function () {
    $payload = telrAdvice('Z');
    $payload['tran_check'] = telrSign($payload);

    Tahseel::gateway('telr')->verifyAndParseWebhook($payload);
})->throws(InvalidWebhookException::class);

it('reads a transaction status through the documented check call', function () {
    Http::fake([
        'secure.telr.com/gateway/order.json' => Http::response($this->fixture('telr/check-authorised.json'), 200),
    ]);

    $result = Tahseel::gateway('telr')->fetchPaymentStatus('A08299C25E0644F309FE2DE42F292BE7D02298F807B3C1CE00C47DC88C9BA763');

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->orderId)->toBe('ORDER-6112')
        ->and($result->amount?->toMinor())->toBe(9500);

    Http::assertSent(fn (Request $request): bool => $request['method'] === 'check'
        && $request['store'] === 1234
        && $request['order']['ref'] === 'A08299C25E0644F309FE2DE42F292BE7D02298F807B3C1CE00C47DC88C9BA763');
});

it('reports a pending check as pending', function () {
    Http::fake([
        'secure.telr.com/gateway/order.json' => Http::response($this->fixture('telr/check-pending.json'), 200),
    ]);

    expect(Tahseel::gateway('telr')->fetchPaymentStatus('A08299C25E0644F309FE2DE42F292BE7D02298F807B3C1CE00C47DC88C9BA763')->status)
        ->toBe(PaymentStatus::Pending);
});

it('refuses a status text it does not recognise', function () {
    $fixture = $this->fixture('telr/check-pending.json');
    $fixture['order']['status']['text'] = 'Something new';

    Http::fake([
        'secure.telr.com/gateway/order.json' => Http::response($fixture, 200),
    ]);

    Tahseel::gateway('telr')->fetchPaymentStatus('A08299C25E0644F309FE2DE42F292BE7D02298F807B3C1CE00C47DC88C9BA763');
})->throws(InvalidWebhookException::class);

it('demands an order reference for a status read', function () {
    Tahseel::gateway('telr')->fetchPaymentStatus('   ');
})->throws(InvalidPaymentRequestException::class);

it('surfaces a telr error instead of inventing a status', function () {
    Http::fake([
        'secure.telr.com/gateway/order.json' => Http::response(['error' => ['code' => 4, 'message' => 'Invalid store ID']], 400),
    ]);

    Tahseel::gateway('telr')->createPayment(telrRequest());
})->throws(GatewayException::class);

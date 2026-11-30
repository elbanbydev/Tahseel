<?php

declare(strict_types=1);

use Tahseel\Gateways\Kashier\KashierSignature;

const KASHIER_TEST_KEY = 'pk_test_kashier_api_key';

const KASHIER_TEST_PAYLOAD = 'amount=250&channel=online%20%7C%20e-commerce&currency=EGP&kashierOrderId=9ad06b17-755b-4e21-9774-aff3e2726ac9&merchantOrderId=ORDER-1042&method=card&orderReference=TEST-ORD-38855&status=SUCCESS&transactionId=TX-249893963&transactionResponseCode=00';

const KASHIER_TEST_HMAC = '69174e8af16273a043897d1913cbe19f965a18f3b0a14a7371c2e8fcf84ea2b6';

function kashierData(): array
{
    return [
        'merchantOrderId' => 'ORDER-1042',
        'kashierOrderId' => '9ad06b17-755b-4e21-9774-aff3e2726ac9',
        'orderReference' => 'TEST-ORD-38855',
        'transactionId' => 'TX-249893963',
        'status' => 'SUCCESS',
        'amount' => 250,
        'currency' => 'EGP',
        'method' => 'card',
        'channel' => 'online | e-commerce',
        'transactionResponseCode' => '00',
        'signatureKeys' => [
            'amount',
            'channel',
            'currency',
            'kashierOrderId',
            'merchantOrderId',
            'method',
            'orderReference',
            'status',
            'transactionId',
            'transactionResponseCode',
        ],
    ];
}

it('builds the signed string from the declared keys, sorted and encoded', function () {
    expect(KashierSignature::payload(kashierData()))->toBe(KASHIER_TEST_PAYLOAD);
});

it('computes the documented HMAC-SHA256 digest', function () {
    expect(KashierSignature::compute(kashierData(), KASHIER_TEST_KEY))->toBe(KASHIER_TEST_HMAC);
});

it('verifies a matching signature', function () {
    expect(KashierSignature::verifyWebhook(kashierData(), KASHIER_TEST_HMAC, KASHIER_TEST_KEY))->toBeTrue()
        ->and(KashierSignature::verifyWebhook(kashierData(), strtoupper(KASHIER_TEST_HMAC), KASHIER_TEST_KEY))->toBeTrue();
});

it('rejects a payload whose amount was changed', function () {
    $data = kashierData();
    $data['amount'] = 1;

    expect(KashierSignature::verifyWebhook($data, KASHIER_TEST_HMAC, KASHIER_TEST_KEY))->toBeFalse();
});

it('rejects a payload with no signatureKeys at all', function () {
    $data = kashierData();
    unset($data['signatureKeys']);

    expect(KashierSignature::verifyWebhook($data, KASHIER_TEST_HMAC, KASHIER_TEST_KEY))->toBeFalse();
});

it('verifies the redirect signature over the received order, minus signature and mode', function () {
    $query = [
        'merchantOrderId' => 'ORDER-1042',
        'status' => 'SUCCESS',
        'amount' => '250.00',
        'signature' => 'ignored',
        'mode' => 'test',
    ];

    $signature = hash_hmac('sha256', KashierSignature::redirectPayload($query), KASHIER_TEST_KEY);

    expect(KashierSignature::redirectPayload($query))->toBe('merchantOrderId=ORDER-1042&status=SUCCESS&amount=250.00')
        ->and(KashierSignature::verifyRedirect($query, $signature, KASHIER_TEST_KEY))->toBeTrue()
        ->and(KashierSignature::verifyRedirect($query, str_repeat('a', 64), KASHIER_TEST_KEY))->toBeFalse();
});

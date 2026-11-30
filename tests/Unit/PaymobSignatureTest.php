<?php

declare(strict_types=1);

use Tahseel\Gateways\Paymob\PaymobSignature;

/**
 * A recorded Paymob transaction callback (see tests/Fixtures/paymob/transaction-processed.json)
 * signed with the test HMAC secret. The concatenation and the digest are
 * pinned so a change in field order, spelling or boolean formatting fails here.
 */
const PAYMOB_TEST_SECRET = 'test-hmac-secret';

const PAYMOB_TEST_CONCAT = '250002026-11-30T00:05:44.592345EGPfalsefalse1920364655123456truefalsefalsefalsetruefalse2175037544705false2346MasterCardcardtrue';

const PAYMOB_TEST_HMAC = 'c7568e679d1dccf2fd87553bbddee5825462335012bedf1817449e863efb96a45f8b3614474541f86972e172a6dd91367c81a1230f0c047cadd90b36036fc0f0';

function paymobTransaction(): array
{
    return [
        'id' => 192036465,
        'pending' => false,
        'amount_cents' => 25000,
        'success' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_standalone_payment' => true,
        'is_voided' => false,
        'is_refunded' => false,
        'is_3d_secure' => true,
        'integration_id' => 5123456,
        'has_parent_transaction' => false,
        'error_occured' => false,
        'created_at' => '2026-11-30T00:05:44.592345',
        'currency' => 'EGP',
        'owner' => 4705,
        'order' => ['id' => 217503754],
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard', 'tenure' => null],
    ];
}

it('concatenates the twenty signed fields in Paymob order', function () {
    expect(PaymobSignature::payload(paymobTransaction()))->toBe(PAYMOB_TEST_CONCAT);
});

it('computes the documented HMAC-SHA512 digest', function () {
    expect(PaymobSignature::compute(paymobTransaction(), PAYMOB_TEST_SECRET))->toBe(PAYMOB_TEST_HMAC);
});

it('accepts the matching signature', function () {
    expect(PaymobSignature::verify(paymobTransaction(), PAYMOB_TEST_HMAC, PAYMOB_TEST_SECRET))->toBeTrue();
});

it('accepts an upper-case signature, because Paymob hex casing is not stable', function () {
    expect(PaymobSignature::verify(paymobTransaction(), strtoupper(PAYMOB_TEST_HMAC), PAYMOB_TEST_SECRET))->toBeTrue();
});

it('rejects a tampered amount', function () {
    $transaction = paymobTransaction();
    $transaction['amount_cents'] = 100;

    expect(PaymobSignature::verify($transaction, PAYMOB_TEST_HMAC, PAYMOB_TEST_SECRET))->toBeFalse();
});

it('rejects a signature made with another secret', function () {
    expect(PaymobSignature::verify(paymobTransaction(), PAYMOB_TEST_HMAC, 'another-secret'))->toBeFalse();
});

it('rejects a missing or empty signature', function (?string $hmac) {
    expect(PaymobSignature::verify(paymobTransaction(), $hmac, PAYMOB_TEST_SECRET))->toBeFalse();
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('rejects a payload missing a signed field instead of guessing', function () {
    $transaction = paymobTransaction();
    unset($transaction['order']);

    expect(PaymobSignature::verify($transaction, PAYMOB_TEST_HMAC, PAYMOB_TEST_SECRET))->toBeFalse();
});

it('treats an explicit null as an empty string, the PHP reading of Paymob nulls', function () {
    $transaction = paymobTransaction();
    $transaction['source_data']['pan'] = null;

    $payload = PaymobSignature::payload($transaction);

    expect($payload)->toContain('falseMasterCardcardtrue')
        ->and($payload)->toStartWith('250002026-11-30T00:05:44.592345EGP');
});

// Shape captured from a real Paymob test-mode redirect (declined card, 2026-11-30).
// Signed here with a throwaway secret; the real signature was checked against the live key.
it('verifies the flat GET redirect Paymob sends the customer back with', function () {
    $secret = 'throwaway-secret';
    $query = [
        'id' => '584586950', 'pending' => 'false', 'amount_cents' => '100', 'success' => 'false',
        'is_auth' => 'false', 'is_capture' => 'false', 'is_standalone_payment' => 'true',
        'is_voided' => 'false', 'is_refunded' => 'false', 'is_3d_secure' => 'true',
        'integration_id' => '6083220', 'profile_id' => '1266061', 'has_parent_transaction' => 'false',
        'order' => '666233235', 'created_at' => '2026-11-30T04:07:30.368369', 'currency' => 'EGP',
        'error_occured' => 'true', 'owner' => '2548637',
        'source_data.type' => 'card', 'source_data.pan' => '0008', 'source_data.sub_type' => 'MasterCard',
        'txn_response_code' => 'ERROR',
    ];
    $query['hmac'] = hash_hmac('sha512', '1002026-11-30T04:07:30.368369EGPtruefalse5845869506083220truefalsefalsefalsetruefalse6662332352548637false0008MasterCardcardfalse', $secret);

    expect(PaymobSignature::verifyRedirect($query, $secret))->toBeTrue();

    $parsed = $query;
    foreach (['source_data.type', 'source_data.pan', 'source_data.sub_type'] as $k) {
        $parsed[str_replace('.', '_', $k)] = $parsed[$k];
        unset($parsed[$k]);
    }
    expect(PaymobSignature::verifyRedirect($parsed, $secret))->toBeTrue();

    $query['success'] = 'true';
    expect(PaymobSignature::verifyRedirect($query, $secret))->toBeFalse();
});

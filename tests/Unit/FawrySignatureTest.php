<?php

declare(strict_types=1);

use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Gateways\Fawry\FawrySignature;

const FAWRY_TEST_SECURE_KEY = '259af31fc2f74453b3a55739b21ae9ef';

const FAWRY_TEST_CHARGE_SIG = '11d31c7dc3417c806a4d8fd7fe4aaf3b19b77fdd28fa8c89f49c0afd32a73f2e';

const FAWRY_TEST_NOTIFY_CONCAT = '9990076204ORDER-1042250.00250.00PAIDPayAtFawry369552233259af31fc2f74453b3a55739b21ae9ef';

const FAWRY_TEST_NOTIFY_SIG = '35799c17b3a793f07272e6ac8e9663bbf55b991d8e52f482b80335d5502506fd';

function fawryNotification(): array
{
    return [
        'requestId' => 'c72827d084ea4b88949d91dd2db4996e',
        'fawryRefNumber' => '9990076204',
        'merchantRefNumber' => 'ORDER-1042',
        'customerName' => 'Ahmed Elbanby',
        'customerMobile' => '01070645696',
        'customerMail' => 'ahmed@example.com',
        'customerMerchantId' => '42',
        'paymentAmount' => 250.0,
        'orderAmount' => 250.0,
        'fawryFees' => 0.0,
        'shippingFees' => 0.0,
        'orderStatus' => 'PAID',
        'paymentMethod' => 'PayAtFawry',
        'paymentTime' => 1676356569911,
        'paymentRefrenceNumber' => '369552233',
        'messageSignature' => FAWRY_TEST_NOTIFY_SIG,
    ];
}

it('signs a charge with plain SHA-256 over the documented fields plus the secure key', function () {
    expect(FawrySignature::charge(
        '1tSa6uxz2nTwlaAmt38enA==',
        'ORDER-1042',
        '42',
        'PayAtFawry',
        '250.00',
        FAWRY_TEST_SECURE_KEY,
    ))->toBe(FAWRY_TEST_CHARGE_SIG);
});

it('signs a notification over its own fields, in order, with an empty payment reference allowed', function () {
    $payload = fawryNotification();

    expect(FawrySignature::notification($payload, FAWRY_TEST_SECURE_KEY))->toBe(FAWRY_TEST_NOTIFY_SIG)
        ->and(FawrySignature::verifyNotification($payload, FAWRY_TEST_SECURE_KEY))->toBeTrue();
});

it('rejects a notification whose amount was changed', function () {
    $payload = fawryNotification();
    $payload['paymentAmount'] = 1.0;

    expect(FawrySignature::verifyNotification($payload, FAWRY_TEST_SECURE_KEY))->toBeFalse();
});

it('rejects a notification with no signature', function () {
    $payload = fawryNotification();
    unset($payload['messageSignature']);

    expect(FawrySignature::verifyNotification($payload, FAWRY_TEST_SECURE_KEY))->toBeFalse();
});

it('rejects a notification signed with another secure key', function () {
    expect(FawrySignature::verifyNotification(fawryNotification(), 'another-key'))->toBeFalse();
});

it('formats amounts the way Fawry hashes them', function (mixed $input, string $expected) {
    expect(FawrySignature::amount($input))->toBe($expected);
})->with([
    'integer' => [250, '250.00'],
    'float' => [250.5, '250.50'],
    'string' => ['350.5', '350.50'],
    'string two decimals' => ['19.99', '19.99'],
]);

it('refuses to hash an amount that is not a number', function () {
    FawrySignature::amount('250 EGP');
})->throws(InvalidSignatureException::class);

it('computes the documented refund signature', function () {
    expect(FawrySignature::refund(
        '1tSa6uxz2nTwlaAmt38enA==',
        '773421563',
        '362.50',
        'Item not as described',
        '259af31fc2f74453b3a55739b21ae9ef',
    ))->toBe('eb4bfdd01dabcfd67dd49469fb678bb0a184ab65c5bf4d21a7384f5faf54dab4');
});

it('computes the documented cancel signature with its own field order', function () {
    expect(FawrySignature::cancel('773421563', '1tSa6uxz2nTwlaAmt38enA==', 'en-gb', '259af31fc2f74453b3a55739b21ae9ef'))
        ->toBe('93888887db4d9b8b0aa331cf1a600a81cc542fd554ab4651c013e68b459845f4');
});

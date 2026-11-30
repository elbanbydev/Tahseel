<?php

declare(strict_types=1);

use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Gateways\Geidea\GeideaSignature;

const GEIDEA_TEST_PASSWORD = 'geidea_api_password';

const GEIDEA_TEST_PUBLIC_KEY = 'pk_test_geidea_public';

const GEIDEA_SESSION_SIGNATURE = '6hQPC7TNd8OZtv3FXgSjSAN9x+wY1ZUTuTp4L9uvuII=';

const GEIDEA_CALLBACK_SIGNATURE = 'bUV5enPnPchB3az4msffBwATf1dJkz4VlAY5wlTKjo4=';

function geideaOrder(): array
{
    return [
        'orderId' => '8473d501-35e0-46ca-f36f-08dbcbcad032',
        'amount' => 250,
        'totalAmount' => 250,
        'currency' => 'EGP',
        'status' => 'Success',
        'merchantPublicKey' => GEIDEA_TEST_PUBLIC_KEY,
        'merchantReferenceId' => 'ORDER-1042',
        'timeStamp' => '30/11/2026 02:25:00',
    ];
}

it('computes the documented create session signature', function () {
    expect(GeideaSignature::session(
        GEIDEA_TEST_PUBLIC_KEY,
        '250.00',
        'EGP',
        'ORDER-1042',
        '2026/11/30 02:25:00',
        GEIDEA_TEST_PASSWORD,
    ))->toBe(GEIDEA_SESSION_SIGNATURE);
});

it('computes the documented callback signature over the order', function () {
    expect(GeideaSignature::callback(geideaOrder(), GEIDEA_TEST_PASSWORD))->toBe(GEIDEA_CALLBACK_SIGNATURE);
});

it('verifies a matching callback signature', function () {
    $payload = ['order' => geideaOrder(), 'signature' => GEIDEA_CALLBACK_SIGNATURE];

    expect(GeideaSignature::verifyCallback($payload, GEIDEA_TEST_PASSWORD))->toBeTrue();
});

it('rejects a callback whose amount was changed', function () {
    $order = geideaOrder();
    $order['amount'] = 1;

    expect(GeideaSignature::verifyCallback(['order' => $order, 'signature' => GEIDEA_CALLBACK_SIGNATURE], GEIDEA_TEST_PASSWORD))->toBeFalse();
});

it('rejects a callback with no signature or no order', function () {
    expect(GeideaSignature::verifyCallback(['order' => geideaOrder()], GEIDEA_TEST_PASSWORD))->toBeFalse()
        ->and(GeideaSignature::verifyCallback(['signature' => GEIDEA_CALLBACK_SIGNATURE], GEIDEA_TEST_PASSWORD))->toBeFalse();
});

it('falls back to the configured public key when the order omits it', function () {
    $order = geideaOrder();
    unset($order['merchantPublicKey']);

    expect(GeideaSignature::callback($order, GEIDEA_TEST_PASSWORD, GEIDEA_TEST_PUBLIC_KEY))->toBe(GEIDEA_CALLBACK_SIGNATURE);
});

it('formats every amount to two decimals before hashing', function () {
    expect(GeideaSignature::amount(250))->toBe('250.00')
        ->and(GeideaSignature::amount(250.5))->toBe('250.50')
        ->and(GeideaSignature::amount('19.9'))->toBe('19.90')
        ->and(GeideaSignature::amount('0.05'))->toBe('0.05');
});

it('refuses to hash a non-numeric amount', function () {
    GeideaSignature::amount('250 EGP');
})->throws(InvalidSignatureException::class);

it('computes the documented refund signature, timestamp first', function () {
    expect(GeideaSignature::refund(
        '11/30/2026 2:25:00 AM',
        GEIDEA_TEST_PUBLIC_KEY,
        '250.00',
        '8473d501-35e0-46ca-f36f-08dbcbcad032',
        GEIDEA_TEST_PASSWORD,
    ))->toBe('Fl9X+Syqvz+RQQ/MRtxXknkeXXJ8+RF4iM2N5nXAH7k=');
});

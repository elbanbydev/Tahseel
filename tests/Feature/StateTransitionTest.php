<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\PaymentPending;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Fawry\FawrySignature;
use Tahseel\Gateways\Kashier\KashierSignature;

// FAWRY_TEST_SECURE_KEY comes from tests/Unit/FawrySignatureTest.php (same value).

function stFawry(array $payload): array
{
    $payload['messageSignature'] = FawrySignature::notification($payload, FAWRY_TEST_SECURE_KEY);

    return $payload;
}

it('dispatches a status change on the same Fawry reference instead of dropping it as a replay', function () {
    Event::fake([PaymentPending::class, PaymentSucceeded::class]);

    $new = $this->fixture('fawry/notification-paid.json');
    $new['orderStatus'] = 'NEW';
    unset($new['paymentRefrenceNumber'], $new['paymentTime']);

    $this->post('/tahseel/webhooks/fawry', stFawry($new))
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $paid = $this->fixture('fawry/notification-paid.json');

    $this->post('/tahseel/webhooks/fawry', stFawry($paid))
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $this->post('/tahseel/webhooks/fawry', stFawry($paid))
        ->assertOk()
        ->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentPending::class, 1);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('drops a Fawry callback older than one already handled, reading paymentTime as epoch milliseconds', function () {
    Event::fake([PaymentPending::class, PaymentSucceeded::class]);

    $paid = $this->fixture('fawry/notification-paid.json');

    $this->post('/tahseel/webhooks/fawry', stFawry($paid))
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $older = $this->fixture('fawry/notification-paid.json');
    $older['orderStatus'] = 'NEW';
    $older['paymentTime'] = 1676356569911 - 3_600_000;
    unset($older['paymentRefrenceNumber']);

    $this->post('/tahseel/webhooks/fawry', stFawry($older))
        ->assertOk()
        ->assertJson(['status' => 'stale']);

    Event::assertNotDispatched(PaymentPending::class);
});

it('dispatches a Paymob pending callback and the success that follows on the same transaction', function () {
    Event::fake([PaymentPending::class, PaymentSucceeded::class]);

    $pending = $this->fixture('paymob/transaction-processed.json');
    $pending['obj']['success'] = false;
    $pending['obj']['pending'] = true;

    $this->postJson(signedUrl($pending), $pending)
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $success = $this->fixture('paymob/transaction-processed.json');

    $this->postJson(signedUrl($success), $success)
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    $this->postJson(signedUrl($success), $success)
        ->assertOk()
        ->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentPending::class, 1);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('reads a Geidea refund from detailedStatus when the signed status stays Success', function () {
    $payload = $this->fixture('geidea/callback-success.json');
    $payload['order']['detailedStatus'] = 'Refunded';

    $event = Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->success)->toBeFalse();
});

it('uses the Geidea per-callback timeStamp for ordering, not the constant order creation date', function () {
    $payload = $this->fixture('geidea/callback-success.json');

    $event = Tahseel::gateway('geidea')->verifyAndParseWebhook($payload);

    expect($event->createdAt)->toBe('30/11/2026 02:25:00');
});

it('maps a signed Kashier refund status to refunded', function () {
    $payload = $this->fixture('kashier/webhook-pay.json');
    $payload['data']['status'] = 'REFUNDED';
    $signature = KashierSignature::compute($payload['data'], 'pk_test_kashier_api_key');

    $event = Tahseel::gateway('kashier')->verifyAndParseWebhook($payload, [], ['x-kashier-signature' => [$signature]]);

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue();
});

it('refuses a signed Kashier status it does not know instead of calling it pending', function () {
    $payload = $this->fixture('kashier/webhook-pay.json');
    $payload['data']['status'] = 'SOMETHING_NEW';
    $signature = KashierSignature::compute($payload['data'], 'pk_test_kashier_api_key');

    Tahseel::gateway('kashier')->verifyAndParseWebhook($payload, [], ['x-kashier-signature' => [$signature]]);
})->throws(InvalidWebhookException::class);

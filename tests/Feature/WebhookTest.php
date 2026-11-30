<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentRefunded;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Events\WebhookReceived;
use Tahseel\Gateways\Paymob\PaymobSignature;

function signedUrl(array $payload, string $secret = 'test-hmac-secret'): string
{
    $hmac = PaymobSignature::compute($payload['obj'], $secret);

    return '/tahseel/webhooks/paymob?hmac='.$hmac;
}

it('accepts a signed callback and dispatches the payment event', function () {
    Event::fake([WebhookReceived::class, PaymentSucceeded::class]);

    $payload = $this->fixture('paymob/transaction-processed.json');

    $this->postJson(signedUrl($payload), $payload)
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Event::assertDispatched(WebhookReceived::class);
    Event::assertDispatched(
        PaymentSucceeded::class,
        fn (PaymentSucceeded $event): bool => $event->event->reference === 'ORDER-1042'
            && $event->event->amount->minor === 25000,
    );
});

it('refuses an unsigned callback and dispatches nothing', function () {
    Event::fake([WebhookReceived::class, PaymentSucceeded::class]);

    $payload = $this->fixture('paymob/transaction-processed.json');

    $this->postJson('/tahseel/webhooks/paymob?hmac='.str_repeat('a', 128), $payload)
        ->assertStatus(401)
        ->assertJson(['status' => 'rejected']);

    Event::assertNotDispatched(WebhookReceived::class);
    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('refuses a callback with no signature', function () {
    $payload = $this->fixture('paymob/transaction-processed.json');

    $this->postJson('/tahseel/webhooks/paymob', $payload)->assertStatus(401);
});

it('ignores a replayed callback', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = $this->fixture('paymob/transaction-processed.json');
    $url = signedUrl($payload);

    $this->postJson($url, $payload)->assertOk()->assertJson(['status' => 'ok']);
    $this->postJson($url, $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('maps a declined transaction to a failure event', function () {
    Event::fake([PaymentFailed::class]);

    $payload = $this->fixture('paymob/transaction-processed.json');
    $payload['obj']['success'] = false;
    $payload['obj']['error_occured'] = true;

    $this->postJson(signedUrl($payload), $payload)->assertOk();

    Event::assertDispatched(
        PaymentFailed::class,
        fn (PaymentFailed $event): bool => $event->event->status->value === 'failed',
    );
});

it('maps a refunded transaction to a refund event', function () {
    Event::fake([PaymentRefunded::class]);

    $payload = $this->fixture('paymob/transaction-processed.json');
    $payload['obj']['is_refunded'] = true;

    $this->postJson(signedUrl($payload), $payload)->assertOk();

    Event::assertDispatched(
        PaymentRefunded::class,
        fn (PaymentRefunded $event): bool => $event->event->refunded === true,
    );
});

it('rejects a webhook type it does not understand', function () {
    $payload = $this->fixture('paymob/transaction-processed.json');
    $payload['type'] = 'CARD_TOKEN';

    $this->postJson(signedUrl($payload), $payload)->assertStatus(400);
});

it('registers a named webhook route at the configured path', function () {
    expect(Route::has('tahseel.webhook'))->toBeTrue()
        ->and(Route::getRoutes()->getByName('tahseel.webhook')->uri())->toBe('tahseel/webhooks/{gateway}');
});

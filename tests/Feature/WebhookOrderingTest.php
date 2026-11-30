<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Tahseel\Events\PaymentSucceeded;

it('drops a callback older than one already handled for the same order', function () {
    Event::fake([PaymentSucceeded::class]);

    $newer = $this->fixture('geidea/callback-success.json');
    $newer['order']['createdDate'] = '2026-11-30T02:25:00.0000000';

    $this->postJson('/tahseel/webhooks/geidea', $newer)->assertOk()->assertJson(['status' => 'ok']);

    $older = $this->fixture('geidea/callback-success.json');
    $older['order']['createdDate'] = '2026-11-30T01:00:00.0000000';
    $older['order']['transactions'][1]['transactionId'] = '3f1c9a52-0000-0000-0000-000000000000';

    $this->postJson('/tahseel/webhooks/geidea', $older)->assertOk()->assertJson(['status' => 'stale']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('accepts a newer callback after an older one', function () {
    Event::fake([PaymentSucceeded::class]);

    $older = $this->fixture('geidea/callback-success.json');
    $older['order']['createdDate'] = '2026-11-30T01:00:00.0000000';

    $this->postJson('/tahseel/webhooks/geidea', $older)->assertOk()->assertJson(['status' => 'ok']);

    $newer = $this->fixture('geidea/callback-success.json');
    $newer['order']['createdDate'] = '2026-11-30T02:25:00.0000000';
    $newer['order']['transactions'][1]['transactionId'] = '3f1c9a52-1111-1111-1111-111111111111';

    $this->postJson('/tahseel/webhooks/geidea', $newer)->assertOk()->assertJson(['status' => 'ok']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
});

it('dispatches an out-of-order callback when ordering is turned off', function () {
    config()->set('tahseel.webhooks.ordering', false);
    Event::fake([PaymentSucceeded::class]);

    $newer = $this->fixture('geidea/callback-success.json');
    $newer['order']['createdDate'] = '2026-11-30T02:25:00.0000000';

    $this->postJson('/tahseel/webhooks/geidea', $newer)->assertOk();

    $older = $this->fixture('geidea/callback-success.json');
    $older['order']['createdDate'] = '2026-11-30T01:00:00.0000000';
    $older['order']['transactions'][1]['transactionId'] = '3f1c9a52-2222-2222-2222-222222222222';

    $this->postJson('/tahseel/webhooks/geidea', $older)->assertOk()->assertJson(['status' => 'ok']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
});

it('never treats a callback without a timestamp as stale', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = $this->fixture('geidea/callback-success.json');
    $payload['order']['createdDate'] = 'not a date';

    $this->postJson('/tahseel/webhooks/geidea', $payload)->assertOk()->assertJson(['status' => 'ok']);
    $this->postJson('/tahseel/webhooks/geidea', $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

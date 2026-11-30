<?php

declare(strict_types=1);

use Tahseel\Data\Money;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Webhooks\WebhookGuard;

function webhookEvent(array $overrides = []): WebhookEvent
{
    return new WebhookEvent(
        gateway: $overrides['gateway'] ?? 'fawry',
        status: PaymentStatus::Succeeded,
        transactionId: $overrides['transactionId'] ?? '',
        orderId: $overrides['orderId'] ?? null,
        reference: $overrides['reference'] ?? 'ORDER-77',
        amount: Money::of('10.00'),
        success: true,
        pending: false,
        refunded: false,
        voided: false,
        createdAt: $overrides['createdAt'] ?? null,
        raw: $overrides['raw'] ?? ['a' => 1],
    );
}

it('keeps two callbacks with no transaction id apart', function () {
    $guard = app(WebhookGuard::class);

    expect($guard->isDuplicate(webhookEvent()))->toBeFalse()
        ->and($guard->isDuplicate(webhookEvent(['raw' => ['a' => 2]])))->toBeFalse()
        ->and($guard->isDuplicate(webhookEvent()))->toBeTrue();
});

it('compares ordering per gateway and per reference', function () {
    $guard = app(WebhookGuard::class);

    expect($guard->isStale(webhookEvent(['transactionId' => '1', 'createdAt' => '2026-11-30T02:00:00Z'])))->toBeFalse()
        ->and($guard->isStale(webhookEvent(['transactionId' => '2', 'createdAt' => '2026-11-30T01:00:00Z'])))->toBeTrue()
        ->and($guard->isStale(webhookEvent(['transactionId' => '3', 'createdAt' => '2026-11-30T01:00:00Z', 'reference' => 'ORDER-88'])))->toBeFalse();
});

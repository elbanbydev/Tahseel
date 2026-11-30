<?php

declare(strict_types=1);

namespace Tahseel\Events;

use Tahseel\Data\WebhookEvent;

/**
 * Dispatched from the webhook endpoint after the signature has been verified.
 */
final readonly class PaymentSucceeded
{
    public function __construct(public WebhookEvent $event) {}
}

<?php

declare(strict_types=1);

namespace Tahseel\Events;

use Tahseel\Models\ManualPayment;

/**
 * A manual payment needs a human: the customer sent proof. Listen to this to tell your team (mail, Slack,
 * a Laravel notification). Tahseel does not send anything itself.
 */
final readonly class ManualPaymentAwaitingReview
{
    /**
     * @param  string  $via  always "customer" for now: the customer sent proof
     */
    public function __construct(public ManualPayment $payment, public string $via) {}
}

<?php

declare(strict_types=1);

namespace Tahseel\Events;

use Tahseel\Models\ManualPayment;

/**
 * A manual payment needs a human: the customer sent proof, or a forwarded
 * transfer text matched it. Listen to this to tell your team (mail, Slack,
 * a Laravel notification). Tahseel does not send anything itself.
 */
final readonly class ManualPaymentAwaitingReview
{
    /**
     * @param  string  $via  "customer" (proof submitted) or "sms" (forwarded text matched)
     */
    public function __construct(public ManualPayment $payment, public string $via) {}
}

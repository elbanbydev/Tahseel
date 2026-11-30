<?php

declare(strict_types=1);

namespace Tahseel\Enums;

/**
 * The state of a manual payment: money that moves outside any gateway API.
 *
 * A manual payment is opened by the package, the customer transfers to the
 * merchant's wallet or InstaPay handle, and a human decides whether the money
 * arrived. Nothing here is a gateway's opinion; it is the merchant's.
 */
enum ManualPaymentStatus: string
{
    /** Opened, waiting for the customer to transfer. */
    case Pending = 'pending';

    /** The customer says they transferred, with a reference or a screenshot. */
    case AwaitingReview = 'awaiting_review';

    /** A human confirmed the money arrived. */
    case Approved = 'approved';

    /** A human said the money did not arrive, or rejected it. */
    case Rejected = 'rejected';

    /** Nobody confirmed it before its window closed. Set by `tahseel:manual:expire`. */
    case Expired = 'expired';

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::AwaitingReview;
    }

    public function isFinal(): bool
    {
        return ! $this->isOpen();
    }
}

<?php

declare(strict_types=1);

namespace Tahseel\Gateways\HyperPay;

use Tahseel\Enums\PaymentStatus;

/**
 * Maps HyperPay's documented result-code families to a normalised status.
 * Anything outside the published success and pending patterns is a failure,
 * which is the safe direction.
 *
 * @see https://developers.primeiropay.com/result-codes (same OPPWA platform)
 */
final class HyperPayResultCodes
{
    /**
     * Success codes: 000.000.*, 000.100.1**, 000.3**, 000.6**, and the
     * "succeeded, review manually" family 000.400.0** / 000.400.100.
     */
    private const SUCCESS_PATTERN = '/\A(000\.000\.|000\.100\.1|000\.[36]|000\.400\.0[^3]|000\.400\.100)/';

    /** Pending codes: 000.200.** plus the two asynchronous-review groups. */
    private const PENDING_PATTERN = '/\A(000\.200|800\.400\.5|100\.400\.500)/';

    public static function status(string $code): PaymentStatus
    {
        if (preg_match(self::SUCCESS_PATTERN, $code) === 1) {
            return PaymentStatus::Succeeded;
        }

        if (preg_match(self::PENDING_PATTERN, $code) === 1) {
            return PaymentStatus::Pending;
        }

        return PaymentStatus::Failed;
    }
}

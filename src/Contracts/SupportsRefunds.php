<?php

declare(strict_types=1);

namespace Tahseel\Contracts;

use Tahseel\Data\OperationResult;
use Tahseel\Data\RefundRequest;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * A driver that can return money for a payment it took.
 *
 * Kept separate from Gateway so a driver only claims what it really does.
 */
interface SupportsRefunds
{
    /**
     * @throws GatewayException
     * @throws InvalidPaymentRequestException
     */
    public function refund(RefundRequest $request): OperationResult;
}

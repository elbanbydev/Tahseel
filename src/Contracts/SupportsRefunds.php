<?php

declare(strict_types=1);

namespace Paykit\Contracts;

use Paykit\Data\OperationResult;
use Paykit\Data\RefundRequest;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidPaymentRequestException;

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

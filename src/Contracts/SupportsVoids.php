<?php

declare(strict_types=1);

namespace Paykit\Contracts;

use Paykit\Data\OperationResult;
use Paykit\Data\VoidRequest;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidPaymentRequestException;

/**
 * A driver that can void a payment before it settles.
 */
interface SupportsVoids
{
    /**
     * @throws GatewayException
     * @throws InvalidPaymentRequestException
     */
    public function void(VoidRequest $request): OperationResult;
}

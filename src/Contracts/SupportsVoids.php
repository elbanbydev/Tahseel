<?php

declare(strict_types=1);

namespace Tahseel\Contracts;

use Tahseel\Data\OperationResult;
use Tahseel\Data\VoidRequest;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;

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

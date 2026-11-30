<?php

declare(strict_types=1);

namespace Tahseel\Contracts;

use Tahseel\Data\CaptureRequest;
use Tahseel\Data\OperationResult;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * A driver that can capture an authorized payment.
 *
 * Capture is the second half of an auth/capture flow: the authorization holds
 * the money, the capture moves it. A driver that only does straight sales does
 * not implement this, and says so instead of pretending.
 */
interface SupportsCapture
{
    /**
     * @throws GatewayException
     * @throws InvalidPaymentRequestException
     */
    public function capture(CaptureRequest $request): OperationResult;
}

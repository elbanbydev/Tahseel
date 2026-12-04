<?php

declare(strict_types=1);

namespace Paykit\Exceptions;

/**
 * Thrown when a payment request is incomplete or internally inconsistent.
 */
final class InvalidPaymentRequestException extends PaykitException {}

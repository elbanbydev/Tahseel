<?php

declare(strict_types=1);

namespace Tahseel\Support;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Tahseel\Exceptions\GatewayException;

/**
 * Turns a transport failure into a Tahseel exception.
 *
 * A timeout is the one error where the honest answer is "we do not know": the
 * gateway may have taken the payment or the refund before the connection died.
 * Leaking a cURL error loses that, so every call goes through here.
 */
trait HandlesTransportFailures
{
    /**
     * @param  Closure(): Response  $call
     *
     * @throws GatewayException
     */
    protected function transport(string $gateway, string $operation, Closure $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $exception) {
            throw GatewayException::unreachable($gateway, $operation, $exception->getMessage());
        }
    }
}

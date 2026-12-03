<?php

declare(strict_types=1);

namespace Tahseel\Testing;

use Closure;
use PHPUnit\Framework\AssertionFailedError;
use Tahseel\Contracts\Gateway;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\TahseelManager;

/**
 * Swapped in by Tahseel::fake(). Every gateway name resolves to a FakeGateway
 * that records its calls, so a merchant's own test can assert "my checkout
 * asked Paymob for exactly this payment" without any credentials or network.
 */
final class FakeTahseelManager extends TahseelManager
{
    /** @var array<string, FakeGateway> */
    private array $fakes = [];

    public function gateway(?string $name = null): Gateway
    {
        $name ??= $this->getDefaultDriver();

        return $this->fakes[$name] ??= new FakeGateway($name);
    }

    /**
     * Assert that a gateway was asked to create a payment, optionally
     * narrowing by the request itself.
     */
    public function assertCreated(string $gateway, ?Closure $match = null): void
    {
        $calls = $this->calls($gateway, 'createPayment');

        if ($match !== null) {
            $calls = array_filter($calls, static fn (array $call): bool => $call['request'] instanceof PaymentRequest && $match($call['request']) === true);
        }

        if ($calls === []) {
            throw new AssertionFailedError(sprintf('The [%s] gateway was never asked to create a matching payment.', $gateway));
        }
    }

    public function assertNothingCreated(): void
    {
        foreach ($this->fakes as $name => $fake) {
            foreach ($fake->calls as $call) {
                if ($call['operation'] === 'createPayment') {
                    throw new AssertionFailedError(sprintf('A payment was created through [%s] while none was expected.', $name));
                }
            }
        }
    }

    public function assertRefunded(string $gateway, ?Closure $match = null): void
    {
        $this->assertOperation($gateway, 'refund', $match);
    }

    public function assertVoided(string $gateway, ?Closure $match = null): void
    {
        $this->assertOperation($gateway, 'void', $match);
    }

    public function assertCaptured(string $gateway, ?Closure $match = null): void
    {
        $this->assertOperation($gateway, 'capture', $match);
    }

    private function assertOperation(string $gateway, string $operation, ?Closure $match): void
    {
        $calls = $this->calls($gateway, $operation);

        if ($match !== null) {
            $calls = array_filter($calls, static fn (array $call): bool => ($call['request'] instanceof RefundRequest || $call['request'] instanceof VoidRequest || $call['request'] instanceof CaptureRequest) && $match($call['request']) === true);
        }

        if ($calls === []) {
            throw new AssertionFailedError(sprintf('The [%s] gateway was never asked for a matching [%s].', $gateway, $operation));
        }
    }

    /**
     * @return list<array{operation: string, request: object}>
     */
    private function calls(string $gateway, string $operation): array
    {
        $fake = $this->fakes[$gateway] ?? null;

        if ($fake === null) {
            return [];
        }

        return array_values(array_filter($fake->calls, static fn (array $call): bool => $call['operation'] === $operation));
    }
}

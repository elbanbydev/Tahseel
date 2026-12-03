<?php

declare(strict_types=1);

namespace Tahseel\Testing;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\SupportsCapture;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Contracts\SupportsVoids;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\InvalidWebhookException;

/**
 * A stand-in gateway used by Tahseel::fake(). It records every call, answers
 * createPayment with a session on a clearly-fake URL, and answers refund,
 * void and capture with a normalised success. It never talks to a network,
 * and it refuses to parse webhooks: only a real driver can verify a real
 * signature, so test your webhook handling with recorded fixtures instead.
 */
final class FakeGateway implements Gateway, SupportsCapture, SupportsRefunds, SupportsVoids
{
    /** @var list<array{operation: string, request: object}> */
    public array $calls = [];

    public function __construct(private readonly string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->calls[] = ['operation' => 'createPayment', 'request' => $request];

        return new PaymentSession(
            gateway: $this->name,
            reference: $request->reference,
            intentionId: 'fake-intention-'.$request->reference,
            orderId: 'fake-order-'.$request->reference,
            checkoutUrl: 'https://tahseel.fake/checkout/'.$this->name.'/'.$request->reference,
            paymentReference: $this->name === 'fawry' ? 'FAKE-'.$request->reference : null,
            raw: ['fake' => true],
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->calls[] = ['operation' => 'refund', 'request' => $request];

        return $this->result('refund');
    }

    public function void(VoidRequest $request): OperationResult
    {
        $this->calls[] = ['operation' => 'void', 'request' => $request];

        return $this->result('void');
    }

    public function capture(CaptureRequest $request): OperationResult
    {
        $this->calls[] = ['operation' => 'capture', 'request' => $request];

        return $this->result('capture');
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        throw new InvalidWebhookException(
            'Tahseel::fake() cannot parse webhooks: only the real driver can verify a signature. Test your webhook handling by posting a recorded fixture to the webhook route instead.',
        );
    }

    private function result(string $operation): OperationResult
    {
        return new OperationResult(
            gateway: $this->name,
            operation: $operation,
            status: PaymentStatus::Succeeded,
            raw: ['fake' => true],
        );
    }
}

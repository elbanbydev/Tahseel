<?php

declare(strict_types=1);

namespace Tahseel\Facades;

use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Tahseel\Contracts\Gateway;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\TahseelManager;
use Tahseel\Testing\FakeTahseelManager;

/**
 * @method static Gateway gateway(?string $name = null)
 * @method static Gateway driver(?string $driver = null)
 * @method static PaymentSession createPayment(PaymentRequest $request, ?string $name = null)
 * @method static WebhookEvent verifyAndParseWebhook(array<string, mixed> $payload, array<string, mixed> $query = [], array<string, mixed> $headers = [], ?string $name = null)
 * @method static OperationResult refund(RefundRequest $request, ?string $name = null)
 * @method static OperationResult void(VoidRequest $request, ?string $name = null)
 * @method static OperationResult capture(CaptureRequest $request, ?string $name = null)
 * @method static string getDefaultDriver()
 *
 * @see TahseelManager
 */
final class Tahseel extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'tahseel';
    }

    /**
     * Swap every gateway for a recording fake, for the merchant's own tests:
     * no credentials, no network. The fake refuses to parse webhooks (only a
     * real driver can verify a signature); test webhook handling with
     * recorded fixtures against the real drivers instead.
     */
    public static function fake(): FakeTahseelManager
    {
        $app = self::getFacadeApplication();

        if ($app === null) {
            throw new RuntimeException('Tahseel::fake() needs a booted Laravel application; call it from a test.');
        }

        $fake = new FakeTahseelManager($app);

        $app->instance('tahseel', $fake);
        $app->instance(TahseelManager::class, $fake);

        return $fake;
    }
}

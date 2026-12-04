<?php

declare(strict_types=1);

namespace Paykit\Facades;

use Illuminate\Support\Facades\Facade;
use Paykit\Contracts\Gateway;
use Paykit\Data\CaptureRequest;
use Paykit\Data\OperationResult;
use Paykit\Data\PaymentRequest;
use Paykit\Data\PaymentSession;
use Paykit\Data\RefundRequest;
use Paykit\Data\VoidRequest;
use Paykit\Data\WebhookEvent;
use Paykit\PaykitManager;
use Paykit\Testing\FakePaykitManager;
use RuntimeException;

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
 * @see PaykitManager
 */
final class Paykit extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'paykit';
    }

    /**
     * Swap every gateway for a recording fake, for the merchant's own tests:
     * no credentials, no network. The fake refuses to parse webhooks (only a
     * real driver can verify a signature); test webhook handling with
     * recorded fixtures against the real drivers instead.
     */
    public static function fake(): FakePaykitManager
    {
        $app = self::getFacadeApplication();

        if ($app === null) {
            throw new RuntimeException('Paykit::fake() needs a booted Laravel application; call it from a test.');
        }

        $fake = new FakePaykitManager($app);

        $app->instance('paykit', $fake);
        $app->instance(PaykitManager::class, $fake);

        return $fake;
    }
}

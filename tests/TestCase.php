<?php

declare(strict_types=1);

namespace Tahseel\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Tahseel\Facades\Tahseel;
use Tahseel\TahseelServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [TahseelServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Tahseel' => Tahseel::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('tahseel.drivers.paymob', [
            'base_url' => 'https://accept.paymob.com',
            'checkout_url' => 'https://eg.checkout.paymob.com/',
            'secret_key' => 'sk_test_abc123',
            'public_key' => 'pk_test_abc123',
            'hmac_secret' => 'test-hmac-secret',
            'api_key' => null,
            'integration_ids' => [5123456],
            'currency' => 'EGP',
            'notification_url' => 'https://example.test/tahseel/webhooks/paymob',
            'redirection_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.fawry', [
            'base_url' => 'https://atfawry.fawrystaging.com',
            'merchant_code' => '1tSa6uxz2nTwlaAmt38enA==',
            'secure_key' => '259af31fc2f74453b3a55739b21ae9ef',
            'payment_method' => 'PayAtFawry',
            'currency' => 'EGP',
            'language' => 'en-gb',
            'notification_url' => 'https://example.test/tahseel/webhooks/fawry',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.kashier', [
            'base_url' => 'https://api.kashier.io',
            'secret_key' => 'ksk_test_secret_123',
            'api_key' => 'pk_test_kashier_api_key',
            'merchant_id' => 'MID-TEST-001',
            'allowed_methods' => 'card,wallet',
            'operation_base_url' => 'https://fep.kashier.io',
            'currency' => 'EGP',
            'notification_url' => 'https://example.test/tahseel/webhooks/kashier',
            'redirection_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.geidea', [
            'base_url' => 'https://api.merchant.geidea.net',
            'checkout_url' => 'https://www.merchant.geidea.net/hpp/checkout/?{sessionId}',
            'public_key' => 'pk_test_geidea_public',
            'api_password' => 'geidea_api_password',
            'currency' => 'EGP',
            'language' => 'en',
            'callback_url' => 'https://example.test/tahseel/webhooks/geidea',
            'return_url' => 'https://example.test/checkout/done',
            'phone_country_code' => '+20',
            'refund_callback_url' => null,
            'timeout' => 10,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function fixture(string $name): array
    {
        $path = __DIR__.'/Fixtures/'.$name;

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new \RuntimeException('Missing fixture '.$path);
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('Fixture '.$path.' is not a JSON object.');
        }

        return $decoded;
    }
}

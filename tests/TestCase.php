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
        // The manual panel uses the web middleware, so sessions and cookies
        // need a key and a store that does not touch the filesystem.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('tahseel-test-key', 2)));
        $app['config']->set('session.driver', 'array');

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

        $app['config']->set('tahseel.drivers.manual', [
            'enabled' => true,
            'default_method' => 'vodafone_cash',
            'methods' => [
                'vodafone_cash' => ['label' => 'Vodafone Cash', 'account' => '01000000000'],
                'instapay' => ['label' => 'InstaPay', 'account' => 'merchant@instapay'],
            ],
            'currency' => 'EGP',
            'expires_after_minutes' => 60,
            'proof' => ['disk' => 'local', 'max_kb' => 1024, 'mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf']],
            'proof_path' => 'tahseel/manual',
            'proof_middleware' => ['web'],
            'panel' => [
                'enabled' => true,
                'path' => 'tahseel/manual/panel',
                'middleware' => ['web'],
                'ability' => 'manage-payments',
                'search' => true,
                'export' => true,
            ],
            'status' => ['enabled' => true],
            'audit' => ['enabled' => true],
        ]);

        $app['config']->set('tahseel.drivers.myfatoorah', [
            'base_url' => 'https://apitest.myfatoorah.com',
            'api_key' => 'test-api-key',
            'webhook_secret' => 'test-webhook-secret',
            'language' => 'EN',
            'callback_url' => 'https://example.test/checkout/done',
            'webhook_url' => 'https://example.test/tahseel/webhooks/myfatoorah',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.tap', [
            'base_url' => 'https://api.tap.payments',
            'secret_key' => 'sk_test_tap_secret',
            'source_id' => 'src_all',
            'redirect_url' => 'https://example.test/checkout/done',
            'webhook_url' => 'https://example.test/tahseel/webhooks/tap',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.hyperpay', [
            'base_url' => 'https://eu-test.oppwa.com',
            'entity_id' => '8a8294185282b95b01528382b4940245',
            'access_token' => 'test-access-token',
            'webhook_secret' => '000102030405060708090a0b0c0d0e0f000102030405060708090a0b0c0d0e0f',
            'payment_type' => 'DB',
            'shopper_result_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.checkoutcom', [
            'base_url' => 'https://api.sandbox.checkout.com',
            'secret_key' => 'sk_sbox_test_secret',
            'webhook_secret' => 'whsk_test_signature_key',
            'processing_channel_id' => null,
            'success_url' => 'https://example.test/checkout/done',
            'failure_url' => null,
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.paypal', [
            'base_url' => 'https://api-m.sandbox.paypal.com',
            'client_id' => 'paypal-test-client-id',
            'client_secret' => 'paypal-test-client-secret',
            'webhook_id' => 'wh_test_paypal_webhook_id',
            'return_url' => 'https://example.test/checkout/done',
            'cancel_url' => null,
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.stripe', [
            'base_url' => 'https://api.stripe.com',
            'secret_key' => 'sk_test_stripe_secret',
            'webhook_secret' => 'whsec_test_signing_secret',
            'webhook_tolerance' => 300,
            'success_url' => 'https://example.test/checkout/done',
            'cancel_url' => null,
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.paystack', [
            'base_url' => 'https://api.paystack.co',
            'secret_key' => 'sk_test_paystack_secret',
            'webhook_secret' => 'whsec_test_paystack_signing_secret',
            'webhook_tolerance' => 300,
            'callback_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.moyasar', [
            'base_url' => 'https://api.moyasar.com',
            'secret_key' => 'sk_test_moyasar_secret',
            'webhook_secret' => 'test_moyasar_webhook_token',
            'callback_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.razorpay', [
            'base_url' => 'https://api.razorpay.com',
            'key_id' => 'rzp_test_key_id',
            'key_secret' => 'test_razorpay_key_secret',
            'webhook_secret' => 'test_razorpay_webhook_secret',
            'callback_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.mercadopago', [
            'base_url' => 'https://api.mercadopago.com',
            'access_token' => 'TEST-mercadopago-access-token',
            'webhook_secret' => 'test_mercadopago_webhook_secret',
            'webhook_tolerance' => 300,
            'success_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.mollie', [
            'base_url' => 'https://api.mollie.com/v2',
            'api_key' => 'test_mollie_api_key',
            'redirect_url' => 'https://example.test/checkout/done',
            'webhook_url' => 'https://example.test/webhooks/mollie',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.adyen', [
            'base_url' => 'https://checkout-test.adyen.com/v71',
            'api_key' => 'test_adyen_api_key',
            'merchant_account' => 'TestMerchantECOM',
            'hmac_key' => '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056',
            'return_url' => 'https://example.test/checkout/done',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.flutterwave', [
            'base_url' => 'https://api.flutterwave.com/v3',
            'secret_key' => 'FLWSECK_TEST-test_secret_key',
            'secret_hash' => 'test_flutterwave_secret_hash',
            'redirect_url' => 'https://example.test/checkout/done',
            'payment_options' => null,
            'title' => null,
            'currency' => 'NGN',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.paytabs', [
            'base_url' => 'https://secure-egypt.paytabs.com',
            'profile_id' => '987654',
            'server_key' => 'SGJNZ96JLG-JDMKHGRWT9-RWRK2KJNRJ',
            'callback_url' => 'https://example.test/tahseel/webhooks/paytabs',
            'return_url' => 'https://example.test/checkout/done',
            'currency' => 'EGP',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.tamara', [
            'base_url' => 'https://api-sandbox.tamara.co',
            'api_token' => 'tamara-api-token',
            'notification_token' => 'tamara-notification-token',
            'country_code' => 'SA',
            'locale' => 'en_US',
            'platform' => 'web',
            'currency' => 'SAR',
            'item_type' => 'Physical',
            'success_url' => 'https://example.test/checkout/done',
            'failure_url' => 'https://example.test/checkout/failed',
            'cancel_url' => 'https://example.test/checkout/cancel',
            'shipping_line1' => '3764 Al Urubah Rd',
            'shipping_region' => 'As Sulimaniyah',
            'shipping_city' => 'Riyadh',
            'account_creation_date' => '31-01-2019',
            'total_order_count' => 3,
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.tabby', [
            'base_url' => 'https://api.tabby.ai',
            'secret_key' => 'sk_test_0192a1b2c3d4',
            'merchant_code' => 'merchant-ae',
            'webhook_auth_header' => 'X-Auth-Key',
            'webhook_auth_value' => 'tabby-webhook-secret',
            'lang' => 'en',
            'currency' => 'AED',
            'item_category' => 'Shoes',
            'success_url' => 'https://example.test/checkout/done',
            'cancel_url' => 'https://example.test/checkout/cancel',
            'failure_url' => 'https://example.test/checkout/failed',
            'shipping_city' => 'Dubai',
            'shipping_address' => 'Sheikh Zayed Rd',
            'shipping_zip' => '00000',
            'buyer_registered_since' => '2024-03-01T00:00:00Z',
            'buyer_loyalty_level' => 0,
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.payu', [
            'base_url' => 'https://secure.payu.com',
            'client_id' => '460718',
            'client_secret' => '22f4175da9f0f72bcce976dd8bd7504f',
            'pos_id' => '145227',
            'second_key' => 'payu-second-key',
            'notify_url' => 'https://example.test/tahseel/webhooks/payu',
            'continue_url' => 'https://example.test/checkout/done',
            'customer_ip' => '127.0.0.1',
            'language' => 'en',
            'currency' => 'PLN',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.viva', [
            'base_url' => 'https://api.vivapayments.com',
            'accounts_url' => 'https://accounts.vivapayments.com',
            'client_id' => 'viva-client-id',
            'client_secret' => 'viva-client-secret',
            'source_code' => '8362',
            'webhook_secret' => 'viva-webhook-secret',
            'checkout_url' => 'https://www.vivapayments.com/web/checkout',
            'request_language' => 'en-GB',
            'payment_timeout' => 0,
            'currency' => 'EUR',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.telr', [
            'base_url' => 'https://secure.telr.com/gateway',
            'store' => 1234,
            'auth_key' => 'mykey1234',
            'secret_key' => 'telr-secret-key',
            'test_mode' => 1,
            'transaction_type' => 'sale',
            'framed' => 0,
            'authorised_url' => 'https://example.test/checkout/done',
            'declined_url' => 'https://example.test/checkout/declined',
            'cancelled_url' => 'https://example.test/checkout/cancelled',
            'currency' => 'AED',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.xendit', [
            'base_url' => 'https://api.xendit.co',
            'secret_key' => 'xnd_development_secret_key',
            'api_version' => '2024-11-11',
            'callback_token' => 'xendit-callback-token',
            'country' => 'ID',
            'currency' => 'IDR',
            'return_url' => 'https://example.test/checkout/done',
            'cancel_url' => 'https://example.test/checkout/cancelled',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.square', [
            'base_url' => 'https://connect.squareup.com',
            'access_token' => 'sandbox-access-token',
            'location_id' => 'L88917AVBK2S5',
            'square_version' => '2026-11-18',
            'signature_key' => 'asdf1234',
            'notification_url' => 'https://example.test/tahseel/webhooks/square',
            'return_url' => 'https://example.test/checkout/done',
            'currency' => 'USD',
            'timeout' => 10,
        ]);

        $app['config']->set('tahseel.drivers.klarna', [
            'base_url' => 'https://api.playground.klarna.com',
            'order_management_url' => null,
            'username' => 'merchant-username',
            'password' => 'merchant-password',
            'purchase_country' => 'SE',
            'locale' => 'en-SE',
            'currency' => 'SEK',
            'return_url' => 'https://example.test/checkout/done',
            'callback_url' => 'https://example.test/tahseel/webhooks/klarna',
            'callback_token' => 'one-time-callback-token',
            'notification_url' => null,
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

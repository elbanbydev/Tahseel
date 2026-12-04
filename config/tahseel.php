<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default gateway
    |--------------------------------------------------------------------------
    |
    | The driver used when you call Tahseel::createPayment() or resolve a
    | gateway without naming one.
    |
    */

    'default' => env('TAHSEEL_GATEWAY', 'paymob'),

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    |
    | When a payment request carries an idempotency key, the returned session
    | is remembered so a retried request does not create a second intention.
    | Set `store` to any configured cache store, or null for the default one.
    |
    */

    'idempotency' => [
        'enabled' => env('TAHSEEL_IDEMPOTENCY', true),
        'store' => env('TAHSEEL_IDEMPOTENCY_STORE'),
        'ttl' => (int) env('TAHSEEL_IDEMPOTENCY_TTL', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Tahseel registers POST {path} (default: tahseel/webhooks/{gateway}).
    | Point Paymob's notification_url at it, e.g.
    | https://your-app.com/tahseel/webhooks/paymob
    |
    | The route is registered on the application's route stack; if you keep
    | webhook routes inside the `api` middleware group, add that group here.
    |
    */

    'webhooks' => [
        'enabled' => env('TAHSEEL_WEBHOOKS', true),
        'path' => env('TAHSEEL_WEBHOOKS_PATH', 'tahseel/webhooks/{gateway}'),
        'middleware' => [],
        'deduplicate' => env('TAHSEEL_WEBHOOKS_DEDUPLICATE', true),

        // Drop a callback that is older than one already handled for the same
        // order, so a retried old status never overwrites a newer one.
        'ordering' => env('TAHSEEL_WEBHOOKS_ORDERING', true),
        'store' => env('TAHSEEL_WEBHOOKS_STORE'),
        'dedupe_ttl' => (int) env('TAHSEEL_WEBHOOKS_DEDUPE_TTL', 172800),
    ],

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    */

    'drivers' => [

        'paymob' => [
            // Intention API origin. Regional hosts: accept.paymob.com (Egypt),
            // uae.paymob.com, ksa.paymob.com, oman.paymob.com.
            'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),

            // Unified Checkout redirect host for your region. Egypt is the default.
            'checkout_url' => env('PAYMOB_CHECKOUT_URL', 'https://eg.checkout.paymob.com/'),

            // Dashboard -> Settings -> API Keys.
            'secret_key' => env('PAYMOB_SECRET_KEY'),
            'public_key' => env('PAYMOB_PUBLIC_KEY'),
            'hmac_secret' => env('PAYMOB_HMAC_SECRET'),

            // Optional. Paymob's refund and void endpoints also accept a
            // short-lived auth token in the body; set the API key and Tahseel
            // mints one per call. The secret key header is always sent.
            'api_key' => env('PAYMOB_API_KEY'),

            // One integration ID per payment method you enabled, e.g. "5123456,5123457".
            'integration_ids' => env('PAYMOB_INTEGRATION_IDS', ''),

            'currency' => env('PAYMOB_CURRENCY', 'EGP'),

            // Used when a payment request does not set its own URLs.
            'notification_url' => env('PAYMOB_NOTIFICATION_URL'),
            'redirection_url' => env('PAYMOB_REDIRECTION_URL'),

            'timeout' => (int) env('PAYMOB_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('PAYMOB_IDEMPOTENCY_TTL', 86400),
        ],

        'fawry' => [
            // Test: https://atfawry.fawrystaging.com, live: https://www.atfawry.com.
            'base_url' => env('FAWRY_BASE_URL', 'https://www.atfawry.com'),

            // From your FawryPay onboarding pack.
            'merchant_code' => env('FAWRY_MERCHANT_CODE'),
            'secure_key' => env('FAWRY_SECURE_KEY'),

            // PayAtFawry is the reference-number flow this driver supports.
            'payment_method' => env('FAWRY_PAYMENT_METHOD', 'PayAtFawry'),

            'currency' => env('FAWRY_CURRENCY', 'EGP'),
            'language' => env('FAWRY_LANGUAGE', 'en-gb'),

            // Registered with Fawry's operations team at merchant setup, and
            // sent per order as orderWebHookUrl.
            'notification_url' => env('FAWRY_NOTIFICATION_URL'),

            'timeout' => (int) env('FAWRY_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('FAWRY_IDEMPOTENCY_TTL', 86400),
        ],

        'kashier' => [
            // Live: https://api.kashier.io, test: https://test-api.kashier.io.
            'base_url' => env('KASHIER_BASE_URL', 'https://api.kashier.io'),

            // Secret key (ksk_test_... / ksk_live_...), sent raw in Authorization.
            'secret_key' => env('KASHIER_SECRET_KEY'),

            // Payment API Key: the api-key header, and the key that signs webhooks.
            'api_key' => env('KASHIER_PAYMENT_API_KEY'),

            // Merchant ID shown in the dashboard, e.g. MID-1234-567.
            'merchant_id' => env('KASHIER_MERCHANT_ID'),

            // Which methods the hosted page offers: "card", "wallet", or "card,wallet".
            'allowed_methods' => env('KASHIER_ALLOWED_METHODS', 'card,wallet'),

            // Order operations (refund, void) live on Kashier's FEP host, not
            // on the payment sessions host. Test: https://test-fep.kashier.io.
            'operation_base_url' => env('KASHIER_OPERATION_BASE_URL', 'https://fep.kashier.io'),

            'currency' => env('KASHIER_CURRENCY', 'EGP'),
            'notification_url' => env('KASHIER_WEBHOOK_URL'),
            'redirection_url' => env('KASHIER_REDIRECT_URL'),

            'timeout' => (int) env('KASHIER_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('KASHIER_IDEMPOTENCY_TTL', 86400),
        ],

        'geidea' => [
            // Egypt: https://api.merchant.geidea.net, KSA: https://api.ksamerchant.geidea.net,
            // UAE: https://api.geidea.ae.
            'base_url' => env('GEIDEA_BASE_URL', 'https://api.merchant.geidea.net'),

            // Geidea's hosted checkout page. {sessionId} is replaced with the session id.
            // Egypt: https://www.merchant.geidea.net/hpp/checkout/?{sessionId}
            // KSA:   https://www.ksamerchant.geidea.net/hpp/checkout/?{sessionId}
            // UAE:   https://payments.geidea.ae/hpp/checkout/?{sessionId}
            'checkout_url' => env('GEIDEA_CHECKOUT_URL', 'https://www.merchant.geidea.net/hpp/checkout/?{sessionId}'),

            // Dashboard -> Developers -> API keys. The merchant public key is the
            // Basic auth username; the API password is the password and the signing key.
            'public_key' => env('GEIDEA_PUBLIC_KEY'),
            'api_password' => env('GEIDEA_API_PASSWORD'),

            'currency' => env('GEIDEA_CURRENCY', 'EGP'),
            'language' => env('GEIDEA_LANGUAGE', 'en'),

            // Geidea only posts callbacks to an https URL, and requires one.
            'callback_url' => env('GEIDEA_CALLBACK_URL'),

            // Where Geidea reports a refund. Defaults to callback_url.
            'refund_callback_url' => env('GEIDEA_REFUND_CALLBACK_URL'),
            'return_url' => env('GEIDEA_RETURN_URL'),

            // Customer phones are split into a country code and a local number.
            'phone_country_code' => env('GEIDEA_PHONE_COUNTRY_CODE', '+20'),

            // Optional fixed zone for the request timestamp; null uses the app timezone.
            'timezone' => env('GEIDEA_TIMEZONE'),

            'timeout' => (int) env('GEIDEA_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('GEIDEA_IDEMPOTENCY_TTL', 86400),
        ],

        'myfatoorah' => [
            // Live: https://api.myfatoorah.com. Test: https://apitest.myfatoorah.com.
            'base_url' => env('MYFATOORAH_BASE_URL', 'https://api.myfatoorah.com'),

            // Dashboard -> Integration Settings -> API Key. Every call is a
            // POST with this token in a Bearer header.
            'api_key' => env('MYFATOORAH_API_KEY'),

            // Mandatory in the dashboard; signs the myfatoorah-signature header
            // of every webhook event (HMAC-SHA-256 over a documented field list).
            'webhook_secret' => env('MYFATOORAH_WEBHOOK_SECRET'),

            // Display language of the invoice page: EN or AR.
            'language' => env('MYFATOORAH_LANGUAGE', 'EN'),

            // Used when a payment request does not set its own URLs.
            'callback_url' => env('MYFATOORAH_CALLBACK_URL'),
            'webhook_url' => env('MYFATOORAH_WEBHOOK_URL'),

            'timeout' => (int) env('MYFATOORAH_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('MYFATOORAH_IDEMPOTENCY_TTL', 86400),
        ],

        'tap' => [
            // One host for test and live; the secret key decides the mode
            // (sk_test_... / sk_live_...). The same key signs webhooks.
            'base_url' => env('TAP_BASE_URL', 'https://api.tap.payments'),

            // Dashboard -> goSell -> API Credentials -> Secret Key.
            'secret_key' => env('TAP_SECRET_KEY'),

            // Which source the hosted page opens with; src_all shows every
            // method the account enables (KNET, mada, cards, ...).
            'source_id' => env('TAP_SOURCE_ID', 'src_all'),

            // Tap requires a redirect url on every hosted charge.
            'redirect_url' => env('TAP_REDIRECT_URL'),
            'webhook_url' => env('TAP_WEBHOOK_URL'),

            'timeout' => (int) env('TAP_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('TAP_IDEMPOTENCY_TTL', 86400),
        ],

        'hyperpay' => [
            // Test: https://eu-test.oppwa.com, live: https://eu-prod.oppwa.com.
            'base_url' => env('HYPERPAY_BASE_URL', 'https://eu-prod.oppwa.com'),

            // From HyperPay support / the back office: the channel's entity ID
            // and the API user's Bearer access token.
            'entity_id' => env('HYPERPAY_ENTITY_ID'),
            'access_token' => env('HYPERPAY_ACCESS_TOKEN'),

            // The 64-character hex secret of the webhook configured in the back
            // office (Administration -> Webhooks). It is the AES-256-GCM key;
            // the authentication tag is the webhook's signature.
            'webhook_secret' => env('HYPERPAY_WEBHOOK_SECRET'),

            // DB (debit, the default) or PA (pre-authorization).
            'payment_type' => env('HYPERPAY_PAYMENT_TYPE', 'DB'),

            // Where the widget sends the payer after paying.
            'shopper_result_url' => env('HYPERPAY_SHOPPER_RESULT_URL'),

            'timeout' => (int) env('HYPERPAY_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('HYPERPAY_IDEMPOTENCY_TTL', 86400),
        ],

        'checkoutcom' => [
            // Live: https://api.checkout.com. Sandbox: https://api.sandbox.checkout.com.
            'base_url' => env('CHECKOUTCOM_BASE_URL', 'https://api.checkout.com'),

            // Dashboard -> Developers -> API keys: the secret key, sent as a
            // Bearer token on every call.
            'secret_key' => env('CHECKOUTCOM_SECRET_KEY'),

            // The signature key generated on the webhook you configure in the
            // Dashboard; it HMAC-SHA-256-signs the raw webhook body into the
            // Cko-Signature header.
            'webhook_secret' => env('CHECKOUTCOM_WEBHOOK_SECRET'),

            // Optional: route charges through a specific processing channel.
            'processing_channel_id' => env('CHECKOUTCOM_PROCESSING_CHANNEL_ID'),

            // Where the hosted page sends the payer afterwards.
            'success_url' => env('CHECKOUTCOM_SUCCESS_URL'),
            'failure_url' => env('CHECKOUTCOM_FAILURE_URL'),

            'timeout' => (int) env('CHECKOUTCOM_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('CHECKOUTCOM_IDEMPOTENCY_TTL', 86400),
        ],

        'paypal' => [
            // Live: https://api-m.paypal.com. Sandbox: https://api-m.sandbox.paypal.com.
            'base_url' => env('PAYPAL_BASE_URL', 'https://api-m.paypal.com'),

            // Developer dashboard -> your REST app: the client id and secret,
            // exchanged for a short-lived OAuth2 token on every call.
            'client_id' => env('PAYPAL_CLIENT_ID'),
            'client_secret' => env('PAYPAL_CLIENT_SECRET'),

            // The webhook id PayPal shows when you subscribe your listener URL
            // in the Developer dashboard. Webhook authenticity is decided by
            // PayPal's own verify-webhook-signature endpoint, and this id is
            // part of that check.
            'webhook_id' => env('PAYPAL_WEBHOOK_ID'),

            // Where paypal.com sends the payer after approval (and on cancel).
            'return_url' => env('PAYPAL_RETURN_URL'),
            'cancel_url' => env('PAYPAL_CANCEL_URL'),

            'timeout' => (int) env('PAYPAL_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('PAYPAL_IDEMPOTENCY_TTL', 86400),
        ],

        'stripe' => [
            // One host for test and live; the key itself (sk_test_ / sk_live_)
            // decides which side you are on.
            'base_url' => env('STRIPE_BASE_URL', 'https://api.stripe.com'),

            // Dashboard -> Developers -> API keys: the secret key, sent as the
            // Basic-auth username on every call.
            'secret_key' => env('STRIPE_SECRET_KEY'),

            // The signing secret (whsec_...) of the webhook endpoint you
            // create in the Dashboard; it HMAC-SHA-256-signs
            // "{timestamp}.{raw body}" into the Stripe-Signature header.
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

            // Seconds of clock drift/replay tolerance on the signed webhook
            // timestamp. Stripe's libraries default to 300; 0 is documented
            // as disabling the recency check, so 0 is rejected.
            'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),

            // Where the hosted page sends the payer afterwards.
            'success_url' => env('STRIPE_SUCCESS_URL'),
            'cancel_url' => env('STRIPE_CANCEL_URL'),

            'timeout' => (int) env('STRIPE_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('STRIPE_IDEMPOTENCY_TTL', 86400),
        ],

        'paystack' => [
            // One host for test and live; the key itself (sk_test_ / sk_live_)
            // decides which side you are on.
            'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),

            // Dashboard -> Settings -> API Keys & Webhooks: the secret key,
            // sent as a Bearer token on every call. Also the key behind the
            // legacy x-paystack-signature webhook header.
            'secret_key' => env('PAYSTACK_SECRET_KEY'),

            // The signing secret (whsec_...) from Developers -> API
            // configuration; it HMAC-SHA-512-signs "{t}.{raw body}" into the
            // current Paystack-Signature webhook header.
            'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),

            // Seconds of clock drift/replay tolerance on the signed webhook
            // timestamp; Paystack documents 300.
            'webhook_tolerance' => (int) env('PAYSTACK_WEBHOOK_TOLERANCE', 300),

            // Where the hosted checkout sends the payer afterwards.
            'callback_url' => env('PAYSTACK_CALLBACK_URL'),

            'timeout' => (int) env('PAYSTACK_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('PAYSTACK_IDEMPOTENCY_TTL', 86400),
        ],

        'moyasar' => [
            // One host for test and live; the key itself (sk_test_ / sk_live_)
            // decides which side you are on.
            'base_url' => env('MOYASAR_BASE_URL', 'https://api.moyasar.com'),

            // Dashboard -> Settings -> API Keys: the secret key, sent as the
            // HTTP Basic username on every call.
            'secret_key' => env('MOYASAR_SECRET_KEY'),

            // The shared secret token you set when registering the webhook;
            // Moyasar echoes it back in each payload's secret_token field.
            // That echo IS the documented verification - there is no signature.
            'webhook_secret' => env('MOYASAR_WEBHOOK_SECRET'),

            // Where the 3DS challenge sends the payer afterwards.
            'callback_url' => env('MOYASAR_CALLBACK_URL'),

            'timeout' => (int) env('MOYASAR_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('MOYASAR_IDEMPOTENCY_TTL', 86400),
        ],

        'razorpay' => [
            // One host for test and live; the key prefix (rzp_test_ /
            // rzp_live_) decides which side you are on.
            'base_url' => env('RAZORPAY_BASE_URL', 'https://api.razorpay.com'),

            // Dashboard -> Settings -> API Keys: the pair, sent as HTTP
            // Basic username:password on every call. The key secret also
            // signs the browser callback's razorpay_signature.
            'key_id' => env('RAZORPAY_KEY_ID'),
            'key_secret' => env('RAZORPAY_KEY_SECRET'),

            // The webhook secret from Dashboard -> Webhooks; it
            // HMAC-SHA-256-signs the raw body into X-Razorpay-Signature.
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),

            // Where the hosted page sends the payer afterwards.
            'callback_url' => env('RAZORPAY_CALLBACK_URL'),

            'timeout' => (int) env('RAZORPAY_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('RAZORPAY_IDEMPOTENCY_TTL', 86400),
        ],

        'adyen' => [
            // Test: https://checkout-test.adyen.com/v71. Live is a
            // per-merchant host ({prefix}-checkout-live.adyenpayments.com),
            // so this stays configuration.
            'base_url' => env('ADYEN_BASE_URL', 'https://checkout-test.adyen.com/v71'),

            // Customer Area -> Developers -> API credentials: the API key,
            // sent in the X-API-Key header.
            'api_key' => env('ADYEN_API_KEY'),

            // The merchant account the payments belong to.
            'merchant_account' => env('ADYEN_MERCHANT_ACCOUNT'),

            // Customer Area -> Developers -> Webhooks -> your endpoint ->
            // Security: the HMAC key, a HEX string. It signs each
            // notification item's documented colon-joined payload.
            'hmac_key' => env('ADYEN_HMAC_KEY'),

            // Where the hosted checkout sends the shopper back.
            'return_url' => env('ADYEN_RETURN_URL'),

            'timeout' => (int) env('ADYEN_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('ADYEN_IDEMPOTENCY_TTL', 86400),
        ],

        'flutterwave' => [
            // One host for test and live; the key prefix (FLWSECK_TEST- /
            // FLWSECK-) decides which side you are on.
            'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com/v3'),

            // Dashboard -> Settings -> API Keys: the secret key, sent as a
            // Bearer token on every call.
            'secret_key' => env('FLUTTERWAVE_SECRET_KEY'),

            // Dashboard -> Settings -> Webhooks: the secret hash. Flutterwave
            // echoes it verbatim in the verif-hash header; it is the only
            // thing in the request that proves the sender, so it is required.
            'secret_hash' => env('FLUTTERWAVE_SECRET_HASH'),

            // Where the hosted page sends the customer back.
            'redirect_url' => env('FLUTTERWAVE_REDIRECT_URL'),

            // Optional: the payment methods to show, comma-separated
            // ("card, ussd, mobilemoneyghana"). Empty means Flutterwave's
            // own default for the account and currency.
            'payment_options' => env('FLUTTERWAVE_PAYMENT_OPTIONS'),

            // Optional: the title on the hosted page.
            'title' => env('FLUTTERWAVE_TITLE'),

            // Refund notifications carry no currency, so this labels their
            // amount. Payments and verifications always bring their own.
            'currency' => env('FLUTTERWAVE_CURRENCY', 'NGN'),

            'timeout' => (int) env('FLUTTERWAVE_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('FLUTTERWAVE_IDEMPOTENCY_TTL', 86400),
        ],

        'paytabs' => [
            // PayTabs runs one host per region and the wrong one fails
            // authentication even with a correct key. Egypt is the
            // default; Saudi, UAE, Oman, Jordan, Kuwait, Qatar, Morocco
            // and Iraq have their own (secure-saudi.paytabs.com, ...).
            'base_url' => env('PAYTABS_BASE_URL', 'https://secure-egypt.paytabs.com'),

            // Dashboard -> Developers -> Key management: the profile id and
            // its Server Key. The key goes in an Authorization header.
            'profile_id' => env('PAYTABS_PROFILE_ID'),
            'server_key' => env('PAYTABS_SERVER_KEY'),

            // The server-to-server callback (IPN) URL, whose body is signed
            // with the Server Key, and the browser return URL.
            'callback_url' => env('PAYTABS_CALLBACK_URL'),
            'return_url' => env('PAYTABS_RETURN_URL'),

            // Only labels an amount whose payload carried no currency.
            'currency' => env('PAYTABS_CURRENCY', 'EGP'),

            'timeout' => (int) env('PAYTABS_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('PAYTABS_IDEMPOTENCY_TTL', 86400),
        ],

        'tamara' => [
            // Tamara's sandbox is https://api-sandbox.tamara.co and its
            // production API https://api.tamara.co.
            'base_url' => env('TAMARA_BASE_URL', 'https://api.tamara.co'),

            // The API token from Tamara's partner portal.
            'api_token' => env('TAMARA_API_TOKEN'),

            // The notification token, which is the HS256 secret Tamara signs
            // its webhook JWTs with.
            'notification_token' => env('TAMARA_NOTIFICATION_TOKEN'),

            // Tamara operates in SA, AE, BH, KW and OM.
            'country_code' => env('TAMARA_COUNTRY_CODE', 'SA'),
            'locale' => env('TAMARA_LOCALE', 'en_US'),
            'platform' => env('TAMARA_PLATFORM', 'web'),
            'currency' => env('TAMARA_CURRENCY', 'SAR'),
            'item_type' => env('TAMARA_ITEM_TYPE', 'Physical'),

            'success_url' => env('TAMARA_SUCCESS_URL'),
            'failure_url' => env('TAMARA_FAILURE_URL'),
            'cancel_url' => env('TAMARA_CANCEL_URL'),

            'shipping_line1' => env('TAMARA_SHIPPING_LINE1'),
            'shipping_region' => env('TAMARA_SHIPPING_REGION'),
            'shipping_city' => env('TAMARA_SHIPPING_CITY'),
            'account_creation_date' => env('TAMARA_ACCOUNT_CREATION_DATE'),
            'total_order_count' => (int) env('TAMARA_TOTAL_ORDER_COUNT', 0),

            'timeout' => (int) env('TAMARA_TIMEOUT', 30),
            'webhook_tolerance' => (int) env('TAMARA_WEBHOOK_TOLERANCE', 300),
            'idempotency_ttl' => (int) env('TAMARA_IDEMPOTENCY_TTL', 86400),
        ],

        'tabby' => [
            // Tabby's region decides the base URL: https://api.tabby.ai for
            // the UAE, https://api.tabby.sa for Saudi Arabia. Tabby's docs
            // warn that a cross-region call can answer 404 or 403.
            'base_url' => env('TABBY_BASE_URL', 'https://api.tabby.ai'),

            // The secret key from the Tabby merchant dashboard.
            'secret_key' => env('TABBY_SECRET_KEY'),

            // The merchant code Tabby gave you.
            'merchant_code' => env('TABBY_MERCHANT_CODE'),

            // Tabby has no webhook signature: you register a header of your
            // own with a value you choose, and that header is the whole
            // documented check. Set both here.
            'webhook_auth_header' => env('TABBY_WEBHOOK_AUTH_HEADER', 'X-Auth-Key'),
            'webhook_auth_value' => env('TABBY_WEBHOOK_AUTH_VALUE'),

            'lang' => env('TABBY_LANG', 'en'),
            'currency' => env('TABBY_CURRENCY', 'AED'),
            'item_category' => env('TABBY_ITEM_CATEGORY', 'General'),

            'success_url' => env('TABBY_SUCCESS_URL'),
            'cancel_url' => env('TABBY_CANCEL_URL'),
            'failure_url' => env('TABBY_FAILURE_URL'),

            'shipping_city' => env('TABBY_SHIPPING_CITY'),
            'shipping_address' => env('TABBY_SHIPPING_ADDRESS'),
            'shipping_zip' => env('TABBY_SHIPPING_ZIP'),
            'buyer_registered_since' => env('TABBY_BUYER_REGISTERED_SINCE'),
            'buyer_loyalty_level' => (int) env('TABBY_BUYER_LOYALTY_LEVEL', 0),

            'timeout' => (int) env('TABBY_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('TABBY_IDEMPOTENCY_TTL', 86400),
        ],

        'payu' => [
            // PayU Global (Europe): https://secure.payu.com. Sandbox:
            // https://secure.snd.payu.com.
            'base_url' => env('PAYU_BASE_URL', 'https://secure.payu.com'),

            // From the POS in the management panel.
            'client_id' => env('PAYU_CLIENT_ID'),
            'client_secret' => env('PAYU_CLIENT_SECRET'),
            'pos_id' => env('PAYU_POS_ID'),

            // The POS's second key, which signs notifications.
            'second_key' => env('PAYU_SECOND_KEY'),

            'notify_url' => env('PAYU_NOTIFY_URL'),
            'continue_url' => env('PAYU_CONTINUE_URL'),
            'customer_ip' => env('PAYU_CUSTOMER_IP', '127.0.0.1'),
            'language' => env('PAYU_LANGUAGE', 'en'),
            'currency' => env('PAYU_CURRENCY', 'PLN'),

            'timeout' => (int) env('PAYU_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('PAYU_IDEMPOTENCY_TTL', 86400),
        ],

        'viva' => [
            // Production: https://api.vivapayments.com. Demo:
            // https://demo-api.vivapayments.com.
            'base_url' => env('VIVA_BASE_URL', 'https://api.vivapayments.com'),

            // Production: https://accounts.vivapayments.com. Demo:
            // https://demo-accounts.vivapayments.com.
            'accounts_url' => env('VIVA_ACCOUNTS_URL', 'https://accounts.vivapayments.com'),

            // Smart Checkout client credentials.
            'client_id' => env('VIVA_CLIENT_ID'),
            'client_secret' => env('VIVA_CLIENT_SECRET'),

            // The 4-digit payment source code from the Viva banking app.
            'source_code' => env('VIVA_SOURCE_CODE'),

            // The webhook signing secret, and the checkout page host.
            'webhook_secret' => env('VIVA_WEBHOOK_SECRET'),
            'checkout_url' => env('VIVA_CHECKOUT_URL', 'https://www.vivapayments.com/web/checkout'),

            'request_language' => env('VIVA_REQUEST_LANGUAGE'),
            'payment_timeout' => (int) env('VIVA_PAYMENT_TIMEOUT', 0),
            'currency' => env('VIVA_CURRENCY', 'EUR'),

            'timeout' => (int) env('VIVA_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('VIVA_IDEMPOTENCY_TTL', 86400),
        ],

        'telr' => [
            'base_url' => env('TELR_BASE_URL', 'https://secure.telr.com/gateway'),

            // Merchant Administration System -> your store id and the API
            // auth key. Both travel in the request body, not a header.
            'store' => env('TELR_STORE'),
            'auth_key' => env('TELR_AUTH_KEY'),

            // The secret key used to sign transaction advice messages.
            'secret_key' => env('TELR_SECRET_KEY'),

            // 1 puts the payment page in test mode.
            'test_mode' => (int) env('TELR_TEST_MODE', 0),

            'transaction_type' => env('TELR_TRANSACTION_TYPE', 'sale'),
            'framed' => (int) env('TELR_FRAMED', 0),

            // Where Telr sends the shopper back, per outcome.
            'authorised_url' => env('TELR_AUTHORISED_URL'),
            'declined_url' => env('TELR_DECLINED_URL'),
            'cancelled_url' => env('TELR_CANCELLED_URL'),

            'currency' => env('TELR_CURRENCY', 'AED'),

            'timeout' => (int) env('TELR_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('TELR_IDEMPOTENCY_TTL', 86400),
        ],

        'xendit' => [
            'base_url' => env('XENDIT_BASE_URL', 'https://api.xendit.co'),

            // Dashboard -> Settings -> Developers -> API keys. Sent as the
            // Basic auth username with an empty password.
            'secret_key' => env('XENDIT_SECRET_KEY'),

            // The documented API version header.
            'api_version' => env('XENDIT_API_VERSION', '2024-11-11'),

            // Dashboard -> Settings -> Developers -> Webhooks: the callback
            // token Xendit echoes in the x-callback-token header.
            'callback_token' => env('XENDIT_CALLBACK_TOKEN'),

            // The market and currency a session defaults to.
            'country' => env('XENDIT_COUNTRY', 'ID'),
            'currency' => env('XENDIT_CURRENCY', 'IDR'),

            'return_url' => env('XENDIT_RETURN_URL'),
            'cancel_url' => env('XENDIT_CANCEL_URL'),

            'timeout' => (int) env('XENDIT_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('XENDIT_IDEMPOTENCY_TTL', 86400),
        ],

        'square' => [
            // Live: https://connect.squareup.com. Sandbox:
            // https://connect.squareupsandbox.com.
            'base_url' => env('SQUARE_BASE_URL', 'https://connect.squareup.com'),

            // Developer Console -> your application -> Access token.
            'access_token' => env('SQUARE_ACCESS_TOKEN'),

            // The location the payment link belongs to.
            'location_id' => env('SQUARE_LOCATION_ID'),

            // Square answers in the shape of the version you name, so pin it.
            'square_version' => env('SQUARE_VERSION', '2026-11-18'),

            // Webhooks -> your subscription: the signature key and the exact
            // notification URL. The URL is part of the signed content, so it
            // has to match what you registered byte for byte.
            'signature_key' => env('SQUARE_SIGNATURE_KEY'),
            'notification_url' => env('SQUARE_NOTIFICATION_URL'),

            'return_url' => env('SQUARE_RETURN_URL'),

            // Used when a callback carries no amount of its own.
            'currency' => env('SQUARE_CURRENCY', 'USD'),

            'timeout' => (int) env('SQUARE_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('SQUARE_IDEMPOTENCY_TTL', 86400),
        ],

        'klarna' => [
            // Playground: https://api.playground.klarna.com. Live:
            // https://api.klarna.com.
            'base_url' => env('KLARNA_BASE_URL', 'https://api.playground.klarna.com'),

            // The Order Management API host (captures and refunds). Same
            // host as the above unless Klarna tells you otherwise.
            'order_management_url' => env('KLARNA_ORDER_MANAGEMENT_URL'),

            // Merchant portal -> Settings -> API credentials: the API
            // username and password, sent as HTTP Basic on every call.
            'username' => env('KLARNA_USERNAME'),
            'password' => env('KLARNA_PASSWORD'),

            // The market and language the session is created for.
            'purchase_country' => env('KLARNA_PURCHASE_COUNTRY', 'SE'),
            'locale' => env('KLARNA_LOCALE', 'en-SE'),
            'currency' => env('KLARNA_CURRENCY', 'SEK'),

            // Where the hosted page sends the customer back, and the URL
            // Klarna posts status updates to.
            'return_url' => env('KLARNA_RETURN_URL'),
            'callback_url' => env('KLARNA_CALLBACK_URL'),

            // The documented way to authenticate a status callback: a
            // one-time token per session, echoed back in the URL. Required.
            'callback_token' => env('KLARNA_CALLBACK_TOKEN'),

            // Optional: the order notification URL sent with placeOrder().
            'notification_url' => env('KLARNA_NOTIFICATION_URL'),

            'timeout' => (int) env('KLARNA_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('KLARNA_IDEMPOTENCY_TTL', 86400),
        ],

        'mollie' => [
            // One host for test and live; the key prefix (test_ /
            // live_) decides which side you are on.
            'base_url' => env('MOLLIE_BASE_URL', 'https://api.mollie.com/v2'),

            // Your Mollie dashboard -> Developers -> API keys, sent as a
            // Bearer token on every call.
            'api_key' => env('MOLLIE_API_KEY'),

            // Mollie webhooks are deliberately UNSIGNED: the POST
            // carries only the payment id, and the documented security
            // model is the authenticated fetch that follows - a fake
            // call can never mark anything paid. No secret to set.

            // Where the hosted page sends the customer back.
            'redirect_url' => env('MOLLIE_REDIRECT_URL'),
            'cancel_url' => env('MOLLIE_CANCEL_URL'),

            // The url Mollie POSTs the (unsigned) payment id to.
            'webhook_url' => env('MOLLIE_WEBHOOK_URL'),

            'timeout' => (int) env('MOLLIE_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('MOLLIE_IDEMPOTENCY_TTL', 86400),
        ],

        'mercadopago' => [
            // One host for test and live; the token prefix (TEST- /
            // APP_USR-) decides which side you are on.
            'base_url' => env('MERCADOPAGO_BASE_URL', 'https://api.mercadopago.com'),

            // Your integrations -> the application's credentials: the
            // access token, sent as a Bearer token on every call.
            'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),

            // Your integrations -> Webhooks: the generated secret
            // signature. It HMAC-SHA-256-signs the documented manifest
            // "id:{data.id};request-id:{x-request-id};ts:{ts};".
            'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),

            // Seconds of tolerance on the notification's millisecond
            // timestamp; the official SDKs default to 300.
            'webhook_tolerance' => (int) env('MERCADOPAGO_WEBHOOK_TOLERANCE', 300),

            // Where the hosted page sends the payer back; the pending and
            // failure urls fall back to the success one.
            'success_url' => env('MERCADOPAGO_SUCCESS_URL'),
            'pending_url' => env('MERCADOPAGO_PENDING_URL'),
            'failure_url' => env('MERCADOPAGO_FAILURE_URL'),

            'timeout' => (int) env('MERCADOPAGO_TIMEOUT', 30),
            'idempotency_ttl' => (int) env('MERCADOPAGO_IDEMPOTENCY_TTL', 86400),
        ],

        /*
        | Manual payments: Vodafone Cash, InstaPay and anything else a customer
        | pays by transferring to you directly. No gateway and no keys: the
        | customer transfers, quotes the reference, and a human confirms it in
        | the panel. That confirmation raises the same events as a callback.
        |
        | The panel stays closed until you name a Gate ability here. Leave it
        | null and the panel routes are not registered at all.
        */
        'manual' => [
            'enabled' => env('TAHSEEL_MANUAL', true),

            'default_method' => env('TAHSEEL_MANUAL_METHOD', 'vodafone_cash'),

            // Where the money lands. "account" is what the customer sees: a
            // wallet number, an InstaPay handle, a bank account.
            'methods' => [
                'vodafone_cash' => [
                    'label' => 'Vodafone Cash',
                    'account' => env('TAHSEEL_VODAFONE_CASH_NUMBER'),
                    // Or several numbers: the one with the fewest open payments takes the next.
                    // 'accounts' => ['01000000001', '01000000002'],
                    // Optional per-payment limits, in minor units (piasters).
                    // 'min_minor' => 1000, 'max_minor' => 3000000,
                ],
                'instapay' => [
                    'label' => 'InstaPay',
                    'account' => env('TAHSEEL_INSTAPAY_HANDLE'),
                ],
            ],

            'currency' => env('TAHSEEL_MANUAL_CURRENCY', 'EGP'),

            // How long a reference stays valid. An expired payment that never
            // got a receipt cannot be approved, whatever the panel shows.
            // A payment whose receipt already arrived can still be decided by
            // a human after the window; see `expire_awaiting_review` below.
            'expires_after_minutes' => (int) env('TAHSEEL_MANUAL_EXPIRES', 1440),

            // A payment with a receipt waiting on a human is not expired by
            // `expireOverdue()` unless you say so. Off by default: the human
            // can still approve it after the window, when they have read the
            // receipt.
            'expire_awaiting_review' => (bool) env('TAHSEEL_MANUAL_EXPIRE_REVIEW', false),

            // Everything below is off until you turn it on.
            'status' => ['enabled' => env('TAHSEEL_MANUAL_STATUS', false)],
            'audit' => ['enabled' => env('TAHSEEL_MANUAL_AUDIT', false)],

            // The customer's proof upload: private disk, served only through
            // the panel, never from a public URL.
            'proof' => [
                'disk' => env('TAHSEEL_MANUAL_PROOF_DISK', 'local'),
                'max_kb' => (int) env('TAHSEEL_MANUAL_PROOF_MAX_KB', 5120),
                'mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
            ],

            // POST {path}/{reference}/proof - the customer's side.
            'proof_path' => env('TAHSEEL_MANUAL_PROOF_PATH', 'tahseel/manual'),
            'proof_middleware' => ['web', 'throttle:30,1'],

            // GET {path} and the two decisions - the merchant's side.
            'panel' => [
                'enabled' => env('TAHSEEL_MANUAL_PANEL', true),
                'path' => env('TAHSEEL_MANUAL_PANEL_PATH', 'tahseel/manual/panel'),
                'middleware' => ['web'],
                'ability' => env('TAHSEEL_MANUAL_PANEL_ABILITY'),
                // Extras, each off until you turn it on.
                'search' => env('TAHSEEL_MANUAL_PANEL_SEARCH', false),
                'export' => env('TAHSEEL_MANUAL_PANEL_EXPORT', false),
                // Panel language: null follows the app's locale; set
                // TAHSEEL_MANUAL_PANEL_LOCALE=ar for an Arabic (RTL) panel.
                'locale' => env('TAHSEEL_MANUAL_PANEL_LOCALE'),
            ],
        ],

    ],

];

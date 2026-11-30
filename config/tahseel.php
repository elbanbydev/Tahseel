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
                    // Opt-in: add 1 to 99 piasters to the amount so an incoming
                    // transfer can be matched by amount alone. Off by default
                    // because the customer pays a little more than the order.
                    'unique_amount' => ['enabled' => false, 'max_offset_minor' => 99],
                ],
                'instapay' => [
                    'label' => 'InstaPay',
                    'account' => env('TAHSEEL_INSTAPAY_HANDLE'),
                    'unique_amount' => ['enabled' => false, 'max_offset_minor' => 99],
                ],
            ],

            'currency' => env('TAHSEEL_MANUAL_CURRENCY', 'EGP'),

            // How long a reference stays valid. An expired payment cannot be
            // approved, whatever the panel shows.
            'expires_after_minutes' => (int) env('TAHSEEL_MANUAL_EXPIRES', 1440),

            // Transfer texts forwarded from your own phone. Off until you set a
            // secret. Tahseel ships NO patterns for any wallet or bank: add one
            // written from a real text you received (see the README), and a
            // text no pattern reads is never turned into a payment.
            'incoming' => [
                'enabled' => env('TAHSEEL_MANUAL_INCOMING', false),
                'secret' => env('TAHSEEL_MANUAL_INCOMING_SECRET'),
                'path' => env('TAHSEEL_MANUAL_INCOMING_PATH', 'tahseel/manual/incoming'),
                'middleware' => ['api', 'throttle:60,1'],
                'tolerance_seconds' => 300,
                // A matched text only moves the payment to "awaiting review".
                // Set true to approve on a match: anyone who learns the secret
                // could then approve payments with a forged text.
                'auto_approve' => env('TAHSEEL_MANUAL_AUTO_APPROVE', false),
                // [['regex' => '/received (?<amount>[\d,.]+) EGP.*ref (?<receipt>\d+)/u', 'method' => 'vodafone_cash']]
                'patterns' => [],
                // Optional ready-made patterns, each tied to a public source and
                // marked with how far to trust it: see `php artisan tahseel:manual:patterns`.
                // Names: vodafone_cash_ar, vodafone_cash_en, e_and_money_ar,
                // orange_cash_ar, instapay_nbe_ar, instapay_nbe_en. None is on by default.
                'presets' => [],
                // Texts to drop before any pattern runs: one-time codes, withdrawals.
                'ignore' => [],
            ],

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
                'bulk_approve' => env('TAHSEEL_MANUAL_PANEL_BULK_APPROVE', false),
            ],
        ],

    ],

];

<?php

declare(strict_types=1);

/**
 * A fake Paymob / Kashier / Fawry / Geidea, for running the whole journey on a
 * laptop with no merchant account.
 *
 * Run it from the package root:
 *
 *   php -S 127.0.0.1:8099 mock/gateway.php
 *
 * Point each driver's base URL at http://127.0.0.1:8099 and keep the secrets
 * below in the application's .env, so the signatures the mock sends are the
 * ones the package expects. The mock's shapes follow the recorded fixtures in
 * tests/Fixtures; it is a plumbing fake, not a byte-for-byte copy of the real
 * gateways, and it is for development only.
 *
 *   PAYMOB_BASE_URL=http://127.0.0.1:8099
 *   PAYMOB_SECRET_KEY=sk_test_mock
 *   PAYMOB_PUBLIC_KEY=pk_test_mock
 *   PAYMOB_HMAC_SECRET=mock-paymob-hmac
 *   PAYMOB_INTEGRATION_IDS=5123456
 *
 *   KASHIER_BASE_URL=http://127.0.0.1:8099
 *   KASHIER_SECRET_KEY=ksk_test_mock
 *   KASHIER_PAYMENT_API_KEY=mock-kashier-api-key
 *   KASHIER_MERCHANT_ID=MID-TEST-001
 *   KASHIER_OPERATION_BASE_URL=http://127.0.0.1:8099
 *
 *   FAWRY_BASE_URL=http://127.0.0.1:8099
 *   FAWRY_MERCHANT_CODE=1tSa6uxz2nTwlaAmt38enA==
 *   FAWRY_SECURE_KEY=mock-fawry-secure-key
 *
 *   GEIDEA_BASE_URL=http://127.0.0.1:8099
 *   GEIDEA_PUBLIC_KEY=pk_test_geidea_public
 *   GEIDEA_API_PASSWORD=mock-geidea-api-password
 *   GEIDEA_CALLBACK_URL=http://127.0.0.1:8000/tahseel/webhooks/geidea
 *
 * Then open http://127.0.0.1:8099/ for a page that starts a payment and pays it.
 */

use Tahseel\Gateways\Fawry\FawrySignature;
use Tahseel\Gateways\Geidea\GeideaSignature;
use Tahseel\Gateways\Kashier\KashierSignature;
use Tahseel\Gateways\Paymob\PaymobSignature;

require __DIR__.'/../vendor/autoload.php';

$stateDir = sys_get_temp_dir().'/tahseel-mock';

if (! is_dir($stateDir)) {
    mkdir($stateDir, 0770, true);
}

$secrets = [
    'paymob' => getenv('MOCK_PAYMOB_HMAC') ?: 'mock-paymob-hmac',
    'kashier' => getenv('MOCK_KASHIER_API_KEY') ?: 'mock-kashier-api-key',
    'fawry' => getenv('MOCK_FAWRY_SECURE_KEY') ?: 'mock-fawry-secure-key',
    'geidea' => getenv('MOCK_GEIDEA_API_PASSWORD') ?: 'mock-geidea-api-password',
];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8099';
$base = 'http://'.$host;
$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];

$fixture = static function (string $name): array {
    $file = __DIR__.'/../tests/Fixtures/'.$name;
    $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

    return is_array($decoded) ? $decoded : [];
};

$save = static function (array $payment) use ($stateDir): void {
    file_put_contents($stateDir.'/'.$payment['id'].'.json', json_encode($payment, JSON_PRETTY_PRINT));
};

$load = static function (string $id) use ($stateDir): ?array {
    if (preg_match('/^[a-z0-9_]+$/i', $id) !== 1) {
        return null;
    }

    $file = $stateDir.'/'.$id.'.json';

    if (! is_file($file)) {
        return null;
    }

    $decoded = json_decode((string) file_get_contents($file), true);

    return is_array($decoded) ? $decoded : null;
};

$json = static function (array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_PRETTY_PRINT);
};

$page = static function (string $title, string $html): void {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>'.htmlspecialchars($title, ENT_QUOTES).'</title>'
        .'<style>body{font-family:system-ui,sans-serif;max-width:44rem;margin:3rem auto;padding:0 1rem;line-height:1.5}'
        .'code{background:#f3f3f3;padding:.1rem .3rem}input[type=text]{width:100%;padding:.4rem}button{padding:.5rem 1rem;margin-right:.5rem}</style>'
        .'</head><body>'.$html.'</body></html>';
};

$post = static function (string $url, string $payload, array $headers = []): array {
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => array_merge(['Content-Type: application/json'], $headers),
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ]);

    $result = @file_get_contents($url, false, $context);
    $status = 0;

    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return ['status' => $status, 'body' => is_string($result) ? $result : ''];
};

// ---------------------------------------------------------------------------
// Starting a payment
// ---------------------------------------------------------------------------

if ($method === 'POST' && $path === '/v1/intention/') {
    $id = 'intent_'.bin2hex(random_bytes(6));
    $cents = (int) ($body['amount'] ?? 0);

    $save([
        'id' => $id,
        'gateway' => 'paymob',
        'amount_cents' => $cents,
        'currency' => (string) ($body['currency'] ?? 'EGP'),
        'reference' => (string) ($body['special_reference'] ?? ''),
        'notify' => (string) ($body['notification_url'] ?? ''),
        'paid' => false,
    ]);

    $json([
        'id' => crc32($id),
        'client_secret' => 'cs_mock_'.$id,
        'intention_order_id' => abs(crc32('order'.$id)),
        'amount' => $cents,
        'currency' => (string) ($body['currency'] ?? 'EGP'),
        'checkout_url' => $base.'/mock/checkout/'.$id,
    ], 201);

    return;
}

if ($method === 'POST' && $path === '/v3/payment/sessions') {
    $id = 'ksess_'.bin2hex(random_bytes(6));
    $amount = (float) ($body['amount'] ?? 0);

    $save([
        'id' => $id,
        'gateway' => 'kashier',
        'amount_cents' => (int) round($amount * 100),
        'currency' => (string) ($body['currency'] ?? 'EGP'),
        'reference' => (string) ($body['order'] ?? $body['merchantOrderId'] ?? ''),
        'notify' => (string) ($body['serverWebhook'] ?? ''),
        'paid' => false,
    ]);

    $json([
        'sessionId' => $id,
        'sessionUrl' => $base.'/mock/checkout/'.$id,
        'status' => 'SUCCESS',
    ]);

    return;
}

if ($method === 'POST' && $path === '/ECommerceWeb/Fawry/payments/charge') {
    $id = 'fawry_'.bin2hex(random_bytes(6));

    $save([
        'id' => $id,
        'gateway' => 'fawry',
        'amount_cents' => (int) round(((float) ($body['amount'] ?? $body['paymentAmount'] ?? 0)) * 100),
        'currency' => (string) ($body['currencyCode'] ?? 'EGP'),
        'reference' => (string) ($body['merchantRefNum'] ?? ''),
        'notify' => (string) ($body['orderWebHookUrl'] ?? ''),
        'paid' => false,
    ]);

    $json([
        'referenceNumber' => (string) random_int(900000000, 999999999),
        'orderRefNumber' => (string) random_int(100000, 999999),
        'expirationTime' => (time() + 86400) * 1000,
        'statusCode' => 200,
        'statusDescription' => 'Ok',
        'mock_id' => $id,
        'checkout_url' => $base.'/mock/checkout/'.$id,
    ]);

    return;
}

if ($method === 'POST' && $path === '/payment-intent/api/v2/direct/session') {
    $id = 'gsess_'.bin2hex(random_bytes(6));
    $amount = (float) ($body['amount'] ?? $body['order']['totalAmount'] ?? $body['totalAmount'] ?? 0);

    $save([
        'id' => $id,
        'gateway' => 'geidea',
        'amount_cents' => (int) round($amount * 100),
        'currency' => (string) ($body['currency'] ?? 'EGP'),
        'reference' => (string) ($body['merchantReferenceId'] ?? $body['order']['merchantReferenceId'] ?? ''),
        'notify' => (string) ($body['callbackUrl'] ?? ''),
        'paid' => false,
    ]);

    $json([
        'responseCode' => '000',
        'responseMessage' => 'Success',
        'session' => [
            'id' => $id,
            'paymentIntentId' => 'pi_'.$id,
            'expiryDate' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
        ],
        'checkout_url' => $base.'/mock/checkout/'.$id,
    ]);

    return;
}

// ---------------------------------------------------------------------------
// Refunds, voids and captures
// ---------------------------------------------------------------------------

if ($method === 'POST' && in_array($path, ['/api/acceptance/void_refund/refund', '/api/acceptance/void_refund/void', '/api/acceptance/capture'], true)) {
    $name = str_contains($path, 'refund') ? 'paymob/refund.json' : (str_contains($path, 'void') ? 'paymob/void.json' : 'paymob/capture.json');
    $payload = $fixture($name);
    $payload['id'] = random_int(100000000, 999999999);
    $payload['amount_cents'] = (int) ($body['amount_cents'] ?? 25000);

    $json($payload, 201);

    return;
}

if ($method === 'POST' && $path === '/api/auth/tokens') {
    $json(['token' => 'mock-auth-token']);

    return;
}

if ($method === 'PUT' && preg_match('#^/v3/orders/([^/]+)$#', $path, $match) === 1) {
    $payload = $fixture('kashier/refund.json');
    $payload['kashierOrderId'] = $match[1];

    $json($payload);

    return;
}

if ($method === 'POST' && $path === '/ECommerceWeb/Fawry/payments/refund') {
    $payload = $fixture('fawry/refund.json');
    $payload['fawryRefNumber'] = (string) ($body['fawryRefNumber'] ?? '');

    $json($payload);

    return;
}

if ($method === 'POST' && $path === '/ECommerceWeb/api/orders/cancel-unpaid-order') {
    $json(['statusCode' => 200, 'statusDescription' => 'Order cancelled']);

    return;
}

if ($method === 'POST' && $path === '/pgw/api/v2/direct/refund') {
    $payload = $fixture('geidea/refund.json');
    $payload['orderId'] = (string) ($body['orderId'] ?? '');

    $json($payload);

    return;
}

// ---------------------------------------------------------------------------
// The fake checkout page
// ---------------------------------------------------------------------------

if ($method === 'GET' && str_starts_with($path, '/mock/checkout/')) {
    $id = substr($path, strlen('/mock/checkout/'));
    $payment = $load($id);

    if ($payment === null) {
        http_response_code(404);
        $page('Unknown payment', '<h1>Unknown payment</h1>');

        return;
    }

    $notify = $payment['notify'] !== '' ? $payment['notify'] : (string) ($_GET['notify'] ?? '');

    $page('Mock checkout', '<h1>Mock checkout</h1>'
        .'<p>Gateway: <code>'.htmlspecialchars((string) $payment['gateway'], ENT_QUOTES).'</code><br>'
        .'Reference: <code>'.htmlspecialchars((string) $payment['reference'], ENT_QUOTES).'</code><br>'
        .'Amount: <code>'.number_format($payment['amount_cents'] / 100, 2).' '.htmlspecialchars((string) $payment['currency'], ENT_QUOTES).'</code></p>'
        .'<form method="post" action="'.$base.'/mock/checkout/'.htmlspecialchars($id, ENT_QUOTES).'">'
        .'<p><label>Callback URL<br><input type="text" name="notify" value="'.htmlspecialchars($notify, ENT_QUOTES).'" placeholder="http://127.0.0.1:8000/tahseel/webhooks/'.$payment['gateway'].'"></label></p>'
        .'<button type="submit" name="action" value="pay">Pay</button>'
        .'<button type="submit" name="action" value="fail">Decline</button>'
        .'</form>');

    return;
}

if ($method === 'POST' && str_starts_with($path, '/mock/checkout/')) {
    $id = substr($path, strlen('/mock/checkout/'));
    $payment = $load($id);

    if ($payment === null) {
        http_response_code(404);
        $page('Unknown payment', '<h1>Unknown payment</h1>');

        return;
    }

    $notify = (string) ($_POST['notify'] ?? $payment['notify']);
    $action = (string) ($_POST['action'] ?? 'pay');
    $success = $action === 'pay';
    $amountCents = (int) $payment['amount_cents'];
    $currency = (string) $payment['currency'];
    $reference = (string) $payment['reference'];
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u');

    $payload = [];
    $headers = [];
    $url = $notify;

    if ($payment['gateway'] === 'paymob') {
        $payload = $fixture('paymob/transaction-processed.json');
        $payload['obj']['id'] = random_int(100000000, 999999999);
        $payload['obj']['amount_cents'] = $amountCents;
        $payload['obj']['currency'] = $currency;
        $payload['obj']['merchant_order_id'] = $reference;
        $payload['obj']['order']['merchant_order_id'] = $reference;
        $payload['obj']['order']['id'] = random_int(100000000, 999999999);
        $payload['obj']['success'] = $success;
        $payload['obj']['created_at'] = $now;
        $url .= (str_contains($url, '?') ? '&' : '?').'hmac='.PaymobSignature::compute($payload['obj'], $secrets['paymob']);
    }

    if ($payment['gateway'] === 'kashier') {
        $payload = $fixture('kashier/webhook-pay.json');
        $payload['data']['merchantOrderId'] = $reference;
        $payload['data']['kashierOrderId'] = 'mock-order-'.$id;
        $payload['data']['transactionId'] = 'TX-'.random_int(100000000, 999999999);
        $payload['data']['amount'] = $amountCents / 100;
        $payload['data']['currency'] = $currency;
        $payload['data']['status'] = $success ? 'SUCCESS' : 'FAILURE';
        $payload['data']['signature'] = KashierSignature::compute($payload['data'], $secrets['kashier']);
        $headers[] = 'x-kashier-signature: '.$payload['data']['signature'];
    }

    if ($payment['gateway'] === 'fawry') {
        $payload = $fixture('fawry/notification-paid.json');
        $payload['merchantRefNumber'] = $reference;
        $payload['fawryRefNumber'] = (string) random_int(9000000000, 9999999999);
        $payload['paymentAmount'] = $amountCents / 100;
        $payload['orderAmount'] = $amountCents / 100;
        $payload['orderStatus'] = $success ? 'PAID' : 'FAILED';
        $payload['paymentTime'] = (int) round(microtime(true) * 1000);
        $payload['messageSignature'] = FawrySignature::notification($payload, $secrets['fawry']);
    }

    if ($payment['gateway'] === 'geidea') {
        $payload = $fixture('geidea/callback-success.json');
        $payload['order']['orderId'] = 'mock-order-'.$id;
        $payload['order']['merchantReferenceId'] = $reference;
        $payload['order']['amount'] = $amountCents / 100;
        $payload['order']['totalAmount'] = $amountCents / 100;
        $payload['order']['settleAmount'] = $amountCents / 100;
        $payload['order']['currency'] = $currency;
        $payload['order']['settleCurrency'] = $currency;
        $payload['order']['status'] = $success ? 'Success' : 'Failed';
        $payload['order']['detailedStatus'] = $success ? 'Paid' : 'Declined';
        $payload['order']['callbackUrl'] = $notify;
        $payload['signature'] = GeideaSignature::callback($payload['order'], $secrets['geidea']);
    }

    // A script can ask what the callback would look like instead of sending it,
    // which is how the journey test drives the whole flow without a live app.
    if ($notify === 'dry-run') {
        $json([
            'gateway' => $payment['gateway'],
            'payload' => $payload,
            'headers' => $headers,
            'hmac' => $payment['gateway'] === 'paymob' ? PaymobSignature::compute($payload['obj'], $secrets['paymob']) : null,
        ]);

        return;
    }

    if ($url === '') {
        $page('No callback URL', '<h1>No callback URL</h1><p>Give the mock the application webhook URL.</p>');

        return;
    }

    $result = $post($url, json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}', $headers);

    $page('Callback sent', '<h1>Callback sent</h1>'
        .'<p>Gateway: <code>'.htmlspecialchars((string) $payment['gateway'], ENT_QUOTES).'</code><br>'
        .'Result: <code>'.($success ? 'paid' : 'declined').'</code><br>'
        .'POST '.htmlspecialchars($url, ENT_QUOTES).' answered <code>'.$result['status'].'</code></p>'
        .'<pre style="background:#f6f6f6;padding:1rem;overflow:auto">'.htmlspecialchars($result['body'], ENT_QUOTES).'</pre>'
        .'<p><a href="'.$base.'/">Back</a></p>');

    return;
}

// ---------------------------------------------------------------------------
// Home
// ---------------------------------------------------------------------------

if ($method === 'GET' && $path === '/') {
    $page('Tahseel mock gateway', '<h1>Tahseel mock gateway</h1>'
        .'<p>Point a driver at <code>'.$base.'</code> and pay through the page it sends you to. '
        .'The mock signs its callbacks with the secrets below; keep them in the application .env.</p>'
        .'<ul>'
        .'<li>Paymob HMAC secret: <code>'.htmlspecialchars($secrets['paymob'], ENT_QUOTES).'</code></li>'
        .'<li>Kashier payment API key: <code>'.htmlspecialchars($secrets['kashier'], ENT_QUOTES).'</code></li>'
        .'<li>Fawry secure key: <code>'.htmlspecialchars($secrets['fawry'], ENT_QUOTES).'</code></li>'
        .'<li>Geidea API password: <code>'.htmlspecialchars($secrets['geidea'], ENT_QUOTES).'</code></li>'
        .'</ul>'
        .'<p>Endpoints: <code>POST /v1/intention/</code>, <code>POST /v3/payment/sessions</code>, '
        .'<code>POST /ECommerceWeb/Fawry/payments/charge</code>, <code>POST /payment-intent/api/v2/direct/session</code>, '
        .'plus the refund, void and capture endpoints each driver calls.</p>');

    return;
}

http_response_code(404);
$json(['message' => 'The mock gateway does not handle '.$method.' '.$path], 404);

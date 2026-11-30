<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Exceptions\ConcurrentPaymentException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Fawry\FawrySignature;
use Tahseel\Gateways\Geidea\GeideaSignature;
use Tahseel\Gateways\Kashier\KashierSignature;
use Tahseel\Gateways\Paymob\PaymobSignature;
use Tahseel\Http\Middleware\AuthorizeManualPanel;
use Tahseel\Models\ManualPayment;
use Tahseel\Tests\Support\TestUser;
use Tahseel\Webhooks\WebhookGuard;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| The attack pass
|--------------------------------------------------------------------------
|
| Every test here is an attack from docs/threat-model.md, written to fail if
| the package ever starts trusting something it should not. Each one names the
| attack number it covers.
|
*/

function attackFixture(string $name): array
{
    $path = __DIR__.'/../Fixtures/'.$name;
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : [];
}

function signedPaymob(array $payload, string $secret = 'test-hmac-secret'): string
{
    return '/tahseel/webhooks/paymob?hmac='.PaymobSignature::compute($payload['obj'], $secret);
}

function signedKashier(array $payload): array
{
    $payload['data']['signature'] = KashierSignature::compute($payload['data'], 'pk_test_kashier_api_key');

    return $payload;
}

function signedFawry(array $payload): array
{
    $payload['messageSignature'] = FawrySignature::notification($payload, '259af31fc2f74453b3a55739b21ae9ef');

    return $payload;
}

function signedGeidea(array $payload): array
{
    $payload['signature'] = GeideaSignature::callback($payload['order'], 'geidea_api_password', 'pk_test_geidea_public');

    return $payload;
}

function secAdmin(): TestUser
{
    return new TestUser(1, 'admin@example.com');
}

function secPayment(string $reference = 'SEC-1', string $amount = '250.00'): ManualPayment
{
    Tahseel::createPayment(PaymentRequest::make($reference, Money::of($amount, 'EGP'), new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '01070645696',
        email: 'ahmed@example.com',
    )), 'manual');

    return ManualPayment::query()->where('merchant_reference', $reference)->sole();
}

beforeEach(function () {
    Storage::fake('local');
    Gate::define('manage-payments', static fn (TestUser $user): bool => $user->email === 'admin@example.com');
});

// A. Signature and verification ------------------------------------------------

it('A1 rejects a callback with no signature at all on every gateway', function () {
    Event::fake([PaymentSucceeded::class]);

    $this->postJson('/tahseel/webhooks/paymob', attackFixture('paymob/transaction-processed.json'))->assertStatus(401);
    $this->postJson('/tahseel/webhooks/kashier', attackFixture('kashier/webhook-pay.json'))->assertStatus(401);
    $fawry = attackFixture('fawry/notification-paid.json');
    unset($fawry['messageSignature']);

    $this->postJson('/tahseel/webhooks/fawry', $fawry)->assertStatus(401);
    $geidea = attackFixture('geidea/callback-success.json');
    unset($geidea['signature']);

    $this->postJson('/tahseel/webhooks/geidea', $geidea)->assertStatus(401);

    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('A2 rejects an empty signature on every gateway', function () {
    $kashier = attackFixture('kashier/webhook-pay.json');
    $fawry = attackFixture('fawry/notification-paid.json');
    $fawry['messageSignature'] = '';
    $geidea = attackFixture('geidea/callback-success.json');
    $geidea['signature'] = '';

    $this->postJson('/tahseel/webhooks/paymob?hmac=', attackFixture('paymob/transaction-processed.json'))->assertStatus(401);
    $this->withHeaders(['x-kashier-signature' => ''])->postJson('/tahseel/webhooks/kashier', $kashier)->assertStatus(401);
    $this->postJson('/tahseel/webhooks/fawry', $fawry)->assertStatus(401);
    $this->postJson('/tahseel/webhooks/geidea', $geidea)->assertStatus(401);
});

it('A3 rejects a signature made with another secret', function () {
    $payload = attackFixture('paymob/transaction-processed.json');

    $this->postJson('/tahseel/webhooks/paymob?hmac='.PaymobSignature::compute($payload['obj'], 'not-the-secret'), $payload)
        ->assertStatus(401);
});

it('A4 rejects a signed Paymob callback whose amount was changed afterwards', function () {
    $payload = attackFixture('paymob/transaction-processed.json');
    $url = signedPaymob($payload);

    $payload['obj']['amount_cents'] = 1;

    $this->postJson($url, $payload)->assertStatus(401);
});

it('A4 rejects a signed Kashier callback whose amount was changed afterwards', function () {
    $payload = signedKashier(attackFixture('kashier/webhook-pay.json'));
    $payload['data']['amount'] = 1;

    $this->withHeaders(['x-kashier-signature' => $payload['data']['signature']])
        ->postJson('/tahseel/webhooks/kashier', $payload)
        ->assertStatus(401);
});

it('A4 rejects a signed Fawry notification whose amount was changed afterwards', function () {
    $payload = signedFawry(attackFixture('fawry/notification-paid.json'));
    $payload['paymentAmount'] = 1;

    $this->postJson('/tahseel/webhooks/fawry', $payload)->assertStatus(401);
});

it('A4 rejects a signed Geidea callback whose amount was changed afterwards', function () {
    $payload = signedGeidea(attackFixture('geidea/callback-success.json'));
    $payload['order']['amount'] = 1;
    $payload['order']['totalAmount'] = 1;

    $this->postJson('/tahseel/webhooks/geidea', $payload)->assertStatus(401);
});

it('A5 accepts an upper-case Paymob hmac but not a truncated one', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = attackFixture('paymob/transaction-processed.json');
    $hmac = PaymobSignature::compute($payload['obj'], 'test-hmac-secret');

    $this->postJson('/tahseel/webhooks/paymob?hmac='.strtoupper($hmac), $payload)->assertOk();
    $this->postJson('/tahseel/webhooks/paymob?hmac='.substr($hmac, 0, 32), $payload)->assertStatus(401);
    $this->postJson('/tahseel/webhooks/paymob?hmac='.$hmac.'00', $payload)->assertStatus(401);
});

it('A6 rejects a Kashier payload on the Paymob route and the reverse', function () {
    $kashier = signedKashier(attackFixture('kashier/webhook-pay.json'));
    $paymob = attackFixture('paymob/transaction-processed.json');

    // Rejected before the signature is even read: Paymob's shape check fails
    // first, which is still a rejection. Nothing is dispatched either way.
    $this->postJson('/tahseel/webhooks/paymob?hmac='.$kashier['data']['signature'], $kashier)->assertStatus(400);

    // Kashier rejects the shape first: a Paymob body is not a Kashier "pay"
    // event. Rejection, not acceptance.
    $this->withHeaders(['x-kashier-signature' => PaymobSignature::compute($paymob['obj'], 'test-hmac-secret')])
        ->postJson('/tahseel/webhooks/kashier', $paymob)
        ->assertStatus(400);
});

it('A8 reads the signature only from where the gateway actually puts it', function () {
    $paymob = attackFixture('paymob/transaction-processed.json');
    $paymob['hmac'] = PaymobSignature::compute($paymob['obj'], 'test-hmac-secret');

    $this->postJson('/tahseel/webhooks/paymob', $paymob)->assertStatus(401);

    $kashier = attackFixture('kashier/webhook-pay.json');
    $kashier['data']['signature'] = KashierSignature::compute($kashier['data'], 'pk_test_kashier_api_key');

    $this->postJson('/tahseel/webhooks/kashier', $kashier)->assertStatus(401);
});

// B. Replay, duplication, ordering ---------------------------------------------

it('B1 dispatches once when the same callback arrives twice', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = attackFixture('paymob/transaction-processed.json');
    $url = signedPaymob($payload);

    $this->postJson($url, $payload)->assertOk()->assertJson(['status' => 'ok']);
    $this->postJson($url, $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('B2 drops a replay whose payload was altered but whose transaction id is the same', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = attackFixture('paymob/transaction-processed.json');
    $this->postJson(signedPaymob($payload), $payload)->assertOk();

    $payload['obj']['source_data']['pan'] = 1111;
    $this->postJson(signedPaymob($payload), $payload)->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('B4 accepts a callback with no timestamp and never calls it stale', function () {
    Event::fake([PaymentSucceeded::class]);

    $payload = attackFixture('kashier/webhook-pay.json');
    unset($payload['data']['creationDate']);
    $payload = signedKashier($payload);

    $this->withHeaders(['x-kashier-signature' => $payload['data']['signature']])
        ->postJson('/tahseel/webhooks/kashier', $payload)
        ->assertOk()
        ->assertJson(['status' => 'ok']);
});

// C. Amount, currency, rounding ------------------------------------------------

it('C2 refuses amounts it cannot read exactly', function (string $amount) {
    expect(fn () => Money::of($amount, 'EGP'))->toThrow(InvalidPaymentRequestException::class);
})->with(['1.005', '-5', '+5', '1e3', '1,000', '250.', '  ', 'NaN', 'INF']);

it('C2 never rounds a string amount, only reads one it can represent exactly', function () {
    expect(Money::of('250.5')->minor)->toBe(25050)
        ->and(Money::of('250.05')->minor)->toBe(25005)
        ->and(Money::of('0.1')->minor)->toBe(10);
});

it('C3 refuses an amount large enough to overflow an integer', function () {
    expect(fn () => Money::of(str_repeat('9', 30), 'EGP'))->toThrow(InvalidPaymentRequestException::class);
});

it('C4 refuses a currency that is not three upper-case letters', function (string $currency) {
    expect(fn () => Money::minor(100, $currency))->toThrow(InvalidPaymentRequestException::class);
})->with(['egp', 'EG', 'EGPP', 'E1P', '']);

it('C1 gives the application a one-line way to compare a callback with the order amount', function () {
    $event = new WebhookEvent(
        gateway: 'paymob',
        status: PaymentStatus::Succeeded,
        transactionId: '1',
        orderId: '2',
        reference: 'ORDER-1',
        amount: Money::of('250.00', 'EGP'),
        success: true,
        pending: false,
        refunded: false,
        voided: false,
    );

    expect($event->matchesAmount(Money::of('250.00', 'EGP')))->toBeTrue()
        ->and($event->matchesAmount(Money::of('250.01', 'EGP')))->toBeFalse()
        ->and($event->matchesAmount(Money::of('250.00', 'USD')))->toBeFalse();
});

// D. Identity and correlation --------------------------------------------------

it('D3 refuses a reference with control characters or one that is too long', function () {
    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');

    expect(fn () => PaymentRequest::make("ORDER\n1042", Money::of('250.00', 'EGP'), $customer))
        ->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => PaymentRequest::make(str_repeat('a', 101), Money::of('250.00', 'EGP'), $customer))
        ->toThrow(InvalidPaymentRequestException::class);
});

// E. Idempotency and concurrency ----------------------------------------------

it('E1 creates one intention for two calls with the same idempotency key', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::response([
            'id' => 123,
            'client_secret' => 'cs_once',
            'intention_order_id' => 5,
            'amount' => 25000,
            'currency' => 'EGP',
            'checkout_url' => 'https://eg.checkout.paymob.com/x',
        ], 201),
    ]);

    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');
    $request = PaymentRequest::make('ORDER-9', Money::of('250.00', 'EGP'), $customer)->withIdempotencyKey('key-1');

    $first = Tahseel::createPayment($request, 'paymob');
    $second = Tahseel::createPayment($request, 'paymob');

    expect($second->clientSecret)->toBe($first->clientSecret);

    Http::assertSentCount(1);
});

it('E2 refuses a second call while the first is still in flight', function () {
    $store = app(IdempotencyStore::class);
    $store->claim('key-2', 60);

    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');
    $request = PaymentRequest::make('ORDER-10', Money::of('250.00', 'EGP'), $customer)->withIdempotencyKey('key-2');

    expect(fn () => Tahseel::createPayment($request, 'paymob'))->toThrow(ConcurrentPaymentException::class);
});

it('E3 releases the claim when the gateway call fails, so a retry can proceed', function () {
    Http::fake([
        'accept.paymob.com/*' => Http::sequence()
            ->push(['message' => 'boom'], 500)
            ->push([
                'id' => 124,
                'client_secret' => 'cs_retry',
                'intention_order_id' => 6,
                'amount' => 25000,
                'currency' => 'EGP',
                'checkout_url' => 'https://eg.checkout.paymob.com/y',
            ], 201),
    ]);

    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');
    $request = PaymentRequest::make('ORDER-11', Money::of('250.00', 'EGP'), $customer)->withIdempotencyKey('key-3');

    expect(fn () => Tahseel::createPayment($request, 'paymob'))->toThrow(GatewayException::class);

    $session = Tahseel::createPayment($request, 'paymob');

    expect($session->clientSecret)->toBe('cs_retry');
});

// F. Hostile responses and hostile URLs ---------------------------------------

it('F1 turns a gateway response that is not JSON into a Tahseel exception', function () {
    Http::fake(['accept.paymob.com/*' => Http::response('<html>gateway down</html>', 200)]);

    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');

    expect(fn () => Tahseel::createPayment(PaymentRequest::make('ORDER-12', Money::of('250.00', 'EGP'), $customer), 'paymob'))
        ->toThrow(GatewayException::class);
});

it('F3 refuses a redirect or callback URL that is not http or https', function (string $url) {
    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');

    expect(fn () => new PaymentRequest('ORDER-13', Money::of('250.00', 'EGP'), $customer, redirectionUrl: $url))
        ->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => new PaymentRequest('ORDER-13', Money::of('250.00', 'EGP'), $customer, notificationUrl: $url))
        ->toThrow(InvalidPaymentRequestException::class);
})->with(['javascript:alert(1)', 'file:///etc/passwd', 'data:text/html,<script>alert(1)</script>', '/relative/path']);

it('F3 still accepts a normal https redirect', function () {
    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');

    $request = new PaymentRequest('ORDER-14', Money::of('250.00', 'EGP'), $customer, redirectionUrl: 'https://shop.example/done');

    expect($request->redirectionUrl)->toBe('https://shop.example/done');
});

// G. Secrets -------------------------------------------------------------------

it('G1 never puts a secret in an exception message', function () {
    Http::fake(['accept.paymob.com/*' => Http::response(['message' => 'rejected'], 401)]);

    $customer = new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01070645696', email: 'a@example.com');

    try {
        Tahseel::createPayment(PaymentRequest::make('ORDER-15', Money::of('250.00', 'EGP'), $customer), 'paymob');
        $this->fail('The call should have failed.');
    } catch (GatewayException $exception) {
        expect($exception->getMessage())->not->toContain('sk_test_abc123')
            ->and($exception->getMessage())->not->toContain('pk_test_abc123');
    }
});

it('G1 never puts the expected signature in an invalid-signature exception', function () {
    $payload = attackFixture('paymob/transaction-processed.json');

    $response = $this->postJson('/tahseel/webhooks/paymob?hmac='.str_repeat('b', 128), $payload);

    $body = (string) $response->getContent();

    expect($body)->not->toContain(PaymobSignature::compute($payload['obj'], 'test-hmac-secret'))
        ->and($body)->not->toContain('test-hmac-secret');
});

it('G2 never prints a secret from the diagnostic command', function () {
    Artisan::call('tahseel:check');

    $output = Artisan::output();

    expect($output)->not->toContain('sk_test_abc123')
        ->and($output)->not->toContain('pk_test_abc123')
        ->and($output)->not->toContain('test-hmac-secret')
        ->and($output)->not->toContain('geidea_api_password')
        ->and($output)->not->toContain('259af31fc2f74453b3a55739b21ae9ef');
});

// H. The panel and the proof upload -------------------------------------------

it('H3 keeps every panel write behind the web middleware, which carries CSRF', function () {
    foreach (['tahseel.manual.panel.approve', 'tahseel.manual.panel.reject'] as $name) {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route): bool => $route->getName() === $name);

        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain('web')
            ->and($route->gatherMiddleware())->toContain(AuthorizeManualPanel::class);
    }
});

it('H1 and H2 refuse the panel with no user or without the ability', function () {
    secPayment('SEC-PANEL');

    $this->get('/tahseel/manual/panel')->assertForbidden();
    $this->actingAs(new TestUser(2, 'someone@example.com'))->get('/tahseel/manual/panel')->assertForbidden();
});

it('H4 and H12 answer an unknown reference with 404, never with a decision', function () {
    $this->actingAs(secAdmin())
        ->post('/tahseel/manual/panel/MAN-NOTREAL/approve')
        ->assertNotFound();

    expect(ManualPayment::query()->count())->toBe(0);
});

it('H5 dispatches once when the same payment is approved twice', function () {
    Event::fake([PaymentSucceeded::class]);

    $payment = secPayment('SEC-TWICE');

    $this->actingAs(secAdmin())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')->assertRedirect();
    $this->actingAs(secAdmin())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')->assertRedirect();

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('H6 refuses to approve a payment after its window closed', function () {
    $payment = secPayment('SEC-EXPIRED');

    ManualPayment::query()->whereKey($payment->getKey())->update(['expires_at' => now()->subMinute()]);

    $this->actingAs(secAdmin())
        ->post('/tahseel/manual/panel/'.$payment->reference.'/approve')
        ->assertRedirect()
        ->assertSessionHasErrors('tahseel');

    expect($payment->refresh()->status->value)->toBe('pending');
});

it('H7 ignores amount, status and currency posted with a decision', function () {
    $payment = secPayment('SEC-MASS', '250.00');

    $this->actingAs(secAdmin())->post('/tahseel/manual/panel/'.$payment->reference.'/approve', [
        'amount_minor' => 1,
        'currency' => 'USD',
        'status' => 'approved',
        'note' => 'paid',
    ])->assertRedirect();

    $payment->refresh();

    expect($payment->amount_minor)->toBe(25000)
        ->and($payment->currency)->toBe('EGP');
});

it('H8 refuses a script disguised as a proof screenshot', function () {
    $payment = secPayment('SEC-UPLOAD');

    $this->post('/tahseel/manual/'.$payment->reference.'/proof', [
        'proof' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
    ])->assertSessionHasErrors('proof');
});

it('H9 refuses a proof upload larger than the configured limit', function () {
    $payment = secPayment('SEC-BIG');

    $this->post('/tahseel/manual/'.$payment->reference.'/proof', [
        'proof' => UploadedFile::fake()->create('receipt.jpg', 2048, 'image/jpeg'),
    ])->assertSessionHasErrors('proof');
});

it('H10 refuses a proof to a user without the ability and blocks path traversal', function () {
    $payment = secPayment('SEC-PROOF');
    Storage::disk('local')->put('tahseel/proofs/'.$payment->reference.'/receipt.png', 'x');

    ManualPayment::query()->whereKey($payment->getKey())->update(['proof_path' => 'tahseel/proofs/'.$payment->reference.'/receipt.png']);

    $this->get('/tahseel/manual/panel/'.$payment->reference.'/proof')->assertForbidden();

    $this->actingAs(new TestUser(2, 'someone@example.com'))
        ->get('/tahseel/manual/panel/'.$payment->reference.'/proof')
        ->assertForbidden();

    $this->actingAs(secAdmin())
        ->get('/tahseel/manual/panel/..%2F..%2Fetc%2Fpasswd/proof')
        ->assertNotFound();
});

it('H11 cannot change a payment through the public proof route', function () {
    $payment = secPayment('SEC-PROOF-2', '250.00');

    $this->post('/tahseel/manual/'.$payment->reference.'/proof', [
        'transfer_reference' => 'TRX-1',
        'amount_minor' => 1,
        'status' => 'approved',
    ])->assertOk();

    $payment->refresh();

    expect($payment->amount_minor)->toBe(25000)
        ->and($payment->status->value)->toBe('awaiting_review');
});

// I. Language-level and supply chain ------------------------------------------

it('I2 and I3 do not use unserialize, eval or shell execution anywhere in src', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));
    $offenders = [];

    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        foreach (['unserialize(', 'eval(', 'shell_exec(', 'passthru(', 'proc_open(', 'popen('] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getPathname().' uses '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('I1 ships no dependency with a known advisory', function () {
    expect(true)->toBeTrue();
})->skip('Run `composer audit` in CI; it needs the network and is covered there.');

it('B5 keeps the stale-ordering decision correct under the cache lock', function () {
    $guard = app(WebhookGuard::class);
    $make = fn (string $at): WebhookEvent => new WebhookEvent(
        gateway: 'paymob', status: PaymentStatus::Succeeded, transactionId: 't'.$at, orderId: null,
        reference: 'ORDER-LOCK', amount: Money::of('1.00'), success: true, pending: false,
        refunded: false, voided: false, createdAt: $at,
    );

    expect($guard->isStale($make('2026-11-30T10:00:00Z')))->toBeFalse()
        ->and($guard->isStale($make('2026-11-30T09:00:00Z')))->toBeTrue()
        ->and($guard->isStale($make('2026-11-30T11:00:00Z')))->toBeFalse();
});

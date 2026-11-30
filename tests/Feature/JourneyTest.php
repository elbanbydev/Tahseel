<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\RefundRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Facades\Tahseel;

uses(RefreshDatabase::class);

const MOCK_PORT = 8137;

function mockUrl(string $path = ''): string
{
    return 'http://127.0.0.1:'.MOCK_PORT.$path;
}

function journeyRequest(string $reference = 'ORDER-7001'): PaymentRequest
{
    return PaymentRequest::make($reference, Money::of('250.00', 'EGP'), new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '01070645696',
        email: 'ahmed@example.com',
    ));
}

beforeAll(function () {
    $root = dirname(__DIR__, 2);
    $process = new Process([PHP_BINARY, '-S', '127.0.0.1:'.MOCK_PORT, $root.'/mock/gateway.php']);
    $process->setWorkingDirectory($root);
    $process->start();

    $GLOBALS['tahseel_mock_process'] = $process;

    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        $context = stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]);

        if (@file_get_contents(mockUrl('/'), false, $context) !== false) {
            return;
        }

        usleep(100_000);
    }

    throw new RuntimeException('The mock gateway did not start on port '.MOCK_PORT.'.');
});

afterAll(function () {
    $process = $GLOBALS['tahseel_mock_process'] ?? null;

    if ($process instanceof Process) {
        $process->stop();
    }
});

it('runs a Paymob payment from intention to signed callback and back for a refund', function () {
    config()->set('tahseel.drivers.paymob.base_url', mockUrl());
    config()->set('tahseel.drivers.paymob.secret_key', 'sk_test_mock');
    config()->set('tahseel.drivers.paymob.public_key', 'pk_test_mock');
    config()->set('tahseel.drivers.paymob.hmac_secret', 'mock-paymob-hmac');

    Event::fake([PaymentSucceeded::class]);

    $session = Tahseel::createPayment(journeyRequest(), 'paymob');

    expect($session->clientSecret)->toStartWith('cs_mock_');

    $id = str_replace('cs_mock_', '', (string) $session->clientSecret);

    $payer = Http::asForm()->post(mockUrl('/mock/checkout/'.$id), ['action' => 'pay', 'notify' => 'dry-run']);

    expect($payer->successful())->toBeTrue();

    $dry = $payer->json();

    $this->postJson('/tahseel/webhooks/paymob?hmac='.$dry['hmac'], $dry['payload'])
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->event->reference === 'ORDER-7001'
        && $event->event->amount->minor === 25000
        && $event->event->amount->currency === 'EGP');

    $result = Tahseel::refund(RefundRequest::forTransaction((string) $dry['payload']['obj']['id']), 'paymob');

    expect($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->operation)->toBe('refund');
});

it('runs a Kashier payment from session to signed webhook', function () {
    config()->set('tahseel.drivers.kashier.base_url', mockUrl());
    config()->set('tahseel.drivers.kashier.api_key', 'mock-kashier-api-key');
    config()->set('tahseel.drivers.kashier.operation_base_url', mockUrl());

    Event::fake([PaymentSucceeded::class]);

    $session = Tahseel::createPayment(journeyRequest('ORDER-7002'), 'kashier');

    expect($session->checkoutUrl)->toContain('/mock/checkout/');

    $id = basename((string) parse_url((string) $session->checkoutUrl, PHP_URL_PATH));

    $payer = Http::asForm()->post(mockUrl('/mock/checkout/'.$id), ['action' => 'pay', 'notify' => 'dry-run']);

    expect($payer->successful())->toBeTrue();

    $dry = $payer->json();

    $signature = str_replace('x-kashier-signature: ', '', $dry['headers'][0]);

    $this->withHeaders(['x-kashier-signature' => $signature])
        ->postJson('/tahseel/webhooks/kashier', $dry['payload'])
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->event->reference === 'ORDER-7002');
});

it('runs a Fawry payment from charge to signed notification', function () {
    config()->set('tahseel.drivers.fawry.base_url', mockUrl());
    config()->set('tahseel.drivers.fawry.merchant_code', '1tSa6uxz2nTwlaAmt38enA==');
    config()->set('tahseel.drivers.fawry.secure_key', 'mock-fawry-secure-key');

    Event::fake([PaymentSucceeded::class]);

    $session = Tahseel::createPayment(journeyRequest('ORDER-7003'), 'fawry');

    expect($session->intentionId)->not->toBe('');

    $id = $session->raw['mock_id'];

    $payer = Http::asForm()->post(mockUrl('/mock/checkout/'.$id), ['action' => 'pay', 'notify' => 'dry-run']);

    expect($payer->successful())->toBeTrue();

    $dry = $payer->json();

    $this->postJson('/tahseel/webhooks/fawry', $dry['payload'])
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->event->reference === 'ORDER-7003'
        && $event->event->amount->minor === 25000);
});

it('runs a Geidea payment from session to signed callback', function () {
    config()->set('tahseel.drivers.geidea.base_url', mockUrl());
    config()->set('tahseel.drivers.geidea.public_key', 'pk_test_geidea_public');
    config()->set('tahseel.drivers.geidea.api_password', 'mock-geidea-api-password');

    Event::fake([PaymentSucceeded::class]);

    $session = Tahseel::createPayment(journeyRequest('ORDER-7004'), 'geidea');

    $payer = Http::asForm()->post(mockUrl('/mock/checkout/'.$session->intentionId), ['action' => 'pay', 'notify' => 'dry-run']);

    expect($payer->successful())->toBeTrue();

    $dry = $payer->json();

    $this->postJson('/tahseel/webhooks/geidea', $dry['payload'])
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->event->reference === 'ORDER-7004'
        && $event->event->amount->minor === 25000);
});

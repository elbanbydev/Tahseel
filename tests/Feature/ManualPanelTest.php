<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Models\ManualPayment;
use Tahseel\Tests\Support\TestUser;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');

    Gate::define('manage-payments', static fn (TestUser $user): bool => $user->email === 'admin@example.com');

    Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
});

function adminUser(): TestUser
{
    return new TestUser(1, 'admin@example.com');
}

function otherUser(): TestUser
{
    return new TestUser(2, 'someone@example.com');
}

function openManualPayment(string $reference = 'ORDER-1042', string $amount = '250.00'): ManualPayment
{
    Tahseel::createPayment(PaymentRequest::make($reference, Money::of($amount, 'EGP'), new Customer(
        firstName: 'Ahmed',
        lastName: 'Elbanby',
        phone: '01070645696',
        email: 'ahmed@example.com',
    )), 'manual');

    return ManualPayment::query()->where('merchant_reference', $reference)->sole();
}

it('shows the panel only to a signed-in user with the ability', function () {
    openManualPayment();

    $this->get('/tahseel/manual/panel')->assertForbidden();

    $this->actingAs(otherUser())->get('/tahseel/manual/panel')->assertForbidden();

    $this->actingAs(adminUser())->get('/tahseel/manual/panel')->assertOk()->assertSee('ORDER-1042');
});

it('closes the panel when no ability is configured', function () {
    config()->set('tahseel.drivers.manual.panel.ability', null);

    $this->actingAs(adminUser())->get('/tahseel/manual/panel')->assertForbidden();
});

it('guards the panel routes with the web middleware and POST only', function () {
    $route = Route::getRoutes()->getByName('tahseel.manual.panel.approve');
    $proofRoute = Route::getRoutes()->getByName('tahseel.manual.proof');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($proofRoute)->not->toBeNull()
        ->and($proofRoute->methods())->toBe(['POST'])
        ->and($proofRoute->gatherMiddleware())->toContain('web');

    $this->actingAs(adminUser())->get('/tahseel/manual/panel/MAN-TEST/approve')->assertStatus(405);
});

it('approves a payment and raises PaymentSucceeded once, with the stored amount', function () {
    $payment = openManualPayment();

    $this->actingAs(adminUser())
        ->post('/tahseel/manual/panel/'.$payment->reference.'/approve', ['note' => 'seen in the wallet'])
        ->assertRedirect();

    $payment->refresh();

    expect($payment->status->value)->toBe('approved')
        ->and($payment->decided_by)->toBe('user:1')
        ->and($payment->decision_note)->toBe('seen in the wallet')
        ->and($payment->decided_at)->not->toBeNull();

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    Event::assertDispatched(PaymentSucceeded::class, function (PaymentSucceeded $event): bool {
        return $event->event->gateway === 'manual'
            && $event->event->reference === 'ORDER-1042'
            && $event->event->amount->minor === 25000
            && $event->event->amount->currency === 'EGP'
            && $event->event->success === true;
    });
});

it('ignores an amount, a currency or a status sent with the approval', function () {
    $payment = openManualPayment();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve', [
        'amount_minor' => 1,
        'amount' => '1.00',
        'currency' => 'USD',
        'status' => 'approved',
        'merchant_reference' => 'ORDER-HIJACKED',
    ])->assertRedirect();

    $payment->refresh();

    expect($payment->amount_minor)->toBe(25000)
        ->and($payment->currency)->toBe('EGP')
        ->and($payment->merchant_reference)->toBe('ORDER-1042');

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->event->amount->minor === 25000
        && $event->event->amount->currency === 'EGP'
        && $event->event->reference === 'ORDER-1042');
});

it('does not raise a second event when the same payment is approved twice', function () {
    $payment = openManualPayment();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')->assertRedirect();
    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')
        ->assertRedirect()
        ->assertSessionHas('tahseel', 'That payment was already decided; nothing changed.');

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('rejects a payment, raises PaymentFailed, and refuses to approve it afterwards', function () {
    $payment = openManualPayment();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/reject')->assertRedirect();

    $payment->refresh();

    expect($payment->status->value)->toBe('rejected');

    Event::assertDispatchedTimes(PaymentFailed::class, 1);

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')
        ->assertRedirect()
        ->assertSessionHasErrors('tahseel');

    expect($payment->refresh()->status->value)->toBe('rejected');
    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('refuses to approve a payment whose window has passed', function () {
    $payment = openManualPayment();

    $payment->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')
        ->assertRedirect()
        ->assertSessionHasErrors('tahseel');

    expect($payment->refresh()->status->value)->toBe('pending');
    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('answers 404 for a reference nobody opened', function () {
    $this->actingAs(adminUser())
        ->post('/tahseel/manual/panel/MAN-DOESNOTEXIST/approve')
        ->assertNotFound();
});

it('takes the customer transfer reference and marks the payment for review', function () {
    $payment = openManualPayment();

    $this->postJson('/tahseel/manual/'.$payment->reference.'/proof', [
        'transfer_reference' => '123456789',
    ])->assertOk()->assertJson(['status' => 'awaiting_review']);

    $payment->refresh();

    expect($payment->status->value)->toBe('awaiting_review')
        ->and($payment->transfer_reference)->toBe('123456789')
        ->and($payment->submitted_at)->not->toBeNull();
});

it('stores a receipt on the private disk and serves it only through the panel', function () {
    $payment = openManualPayment();

    $this->post('/tahseel/manual/'.$payment->reference.'/proof', [
        'proof' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf'),
    ])->assertOk();

    $payment->refresh();

    expect($payment->proof_path)->toStartWith('tahseel/proofs/'.$payment->reference.'/');

    Storage::disk('local')->assertExists((string) $payment->proof_path);

    $this->get('/tahseel/manual/panel/'.$payment->reference.'/proof')->assertForbidden();
    $this->actingAs(otherUser())->get('/tahseel/manual/panel/'.$payment->reference.'/proof')->assertForbidden();
    $this->actingAs(adminUser())->get('/tahseel/manual/panel/'.$payment->reference.'/proof')->assertOk();
});

it('refuses a receipt that is not an image or a pdf', function () {
    $payment = openManualPayment();

    $this->post('/tahseel/manual/'.$payment->reference.'/proof', [
        'proof' => UploadedFile::fake()->create('shell.php', 2, 'application/x-php'),
    ], ['Accept' => 'application/json'])->assertStatus(422);

    expect($payment->refresh()->proof_path)->toBeNull();
});

it('refuses a submission with neither a reference nor a receipt', function () {
    $payment = openManualPayment();

    $this->postJson('/tahseel/manual/'.$payment->reference.'/proof', [])->assertStatus(422);
});

it('refuses proof on a payment that was already decided', function () {
    $payment = openManualPayment();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve');

    $this->postJson('/tahseel/manual/'.$payment->reference.'/proof', ['transfer_reference' => '123'])
        ->assertStatus(409);
});

it('answers 404 for proof against a reference nobody opened', function () {
    $this->postJson('/tahseel/manual/MAN-DOESNOTEXIST/proof', ['transfer_reference' => '123'])
        ->assertNotFound();
});

it('renders the panel in Arabic with RTL when the panel locale is ar', function () {
    config()->set('tahseel.drivers.manual.panel.locale', 'ar');

    openManualPayment();

    $this->actingAs(adminUser())->get('/tahseel/manual/panel')
        ->assertOk()
        ->assertSee('lang="ar"', false)
        ->assertSee('dir="rtl"', false)
        ->assertSee('المدفوعات اليدوية')
        ->assertSee('قبول')
        ->assertDontSee('>Approve<', false);
});

it('keeps the panel in English by default and honours an app Arabic locale', function () {
    openManualPayment();

    $this->actingAs(adminUser())->get('/tahseel/manual/panel')
        ->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('>Approve<', false);

    app()->setLocale('ar');

    $this->actingAs(adminUser())->get('/tahseel/manual/panel')
        ->assertOk()
        ->assertSee('المدفوعات اليدوية');
});

it('flashes decisions in the panel locale', function () {
    config()->set('tahseel.drivers.manual.panel.locale', 'ar');

    $payment = openManualPayment();
    app(ManualPayments::class)->submitProof($payment->reference, 'VOD-1234');
    $payment->refresh();

    $this->actingAs(adminUser())->post('/tahseel/manual/panel/'.$payment->reference.'/approve')
        ->assertRedirect()
        ->assertSessionHas('tahseel', 'تم قبول الدفعة.');
});

it('paginates the panel at fifty payments and keeps the filter on page two', function () {
    foreach (range(1, 55) as $i) {
        openManualPayment(sprintf('ORDER-PAGE-%03d', $i));
    }

    $first = $this->actingAs(adminUser())->get('/tahseel/manual/panel')->assertOk();
    $first->assertSee('page=2', false);

    $this->actingAs(adminUser())->get('/tahseel/manual/panel?status=open&page=2')
        ->assertOk()
        ->assertSee('ORDER-PAGE-005');
});

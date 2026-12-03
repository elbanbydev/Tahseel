<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Events\ManualPaymentAwaitingReview;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Models\ManualPayment;
use Tahseel\Tests\Support\TestUser;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::define('manage-payments', static fn (TestUser $user): bool => $user->email === 'admin@example.com');
});

function toolsPayment(string $ref, string $amount = '250.00', string $name = 'Ahmed'): ManualPayment
{
    Tahseel::createPayment(PaymentRequest::make($ref, Money::of($amount, 'EGP'), new Customer(firstName: $name, lastName: 'Test', phone: '01000000009', email: 'a@example.com')), 'manual');

    return ManualPayment::query()->where('merchant_reference', $ref)->sole();
}

it('keeps an audit trail of who did what', function () {
    $payment = toolsPayment('ORDER-1');
    app(ManualPayments::class)->submitProof($payment->reference, 'R-1');
    app(ManualPayments::class)->approve($payment->reference, 'user:7', 'looks right');

    $events = DB::table('tahseel_manual_events')->where('payment_reference', $payment->reference)->orderBy('id')->get();

    expect($events->pluck('event')->all())->toBe(['opened', 'proof_submitted', 'approved'])
        ->and($events->last()->actor)->toBe('user:7');
});

it('announces a payment that needs a human, once per submission', function () {
    Event::fake([ManualPaymentAwaitingReview::class]);

    $payment = toolsPayment('ORDER-1');
    app(ManualPayments::class)->submitProof($payment->reference, 'R-1');

    Event::assertDispatched(ManualPaymentAwaitingReview::class, static fn ($e) => $e->via === 'customer' && $e->payment->reference === $payment->reference);
});

it('shows the customer a status and nothing private', function () {
    $payment = toolsPayment('ORDER-1');

    $this->getJson('/tahseel/manual/'.$payment->reference.'/status')
        ->assertOk()
        ->assertExactJson([
            'status' => 'pending',
            'reference' => $payment->reference,
            'amount' => '250.00 EGP',
            'expires_at' => $payment->expires_at->toIso8601String(),
        ]);

    $payment->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->getJson('/tahseel/manual/'.$payment->reference.'/status')->assertJsonPath('status', 'expired');
    $this->getJson('/tahseel/manual/MAN-NOPE/status')->assertNotFound();
});

it('spreads payments over several accounts of one method', function () {
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.accounts', ['01000000001', '01000000002']);

    $accounts = [toolsPayment('A')->account, toolsPayment('B')->account, toolsPayment('C')->account, toolsPayment('D')->account];

    expect(array_count_values($accounts))->toBe(['01000000001' => 2, '01000000002' => 2]);
});

it('searches, filters and exports in the panel, and keeps the panel closed to others', function () {
    toolsPayment('ORDER-AAA', '100.00', 'Mona');
    toolsPayment('ORDER-BBB', '200.00', '=HYPERLINK("x")');

    $this->actingAs(otherUser())->get('/tahseel/manual/panel?q=Mona')->assertForbidden();
    $this->actingAs(otherUser())->get('/tahseel/manual/panel/export')->assertForbidden();

    $this->actingAs(adminUser())->get('/tahseel/manual/panel?q=Mona')
        ->assertOk()->assertSee('ORDER-AAA')->assertDontSee('ORDER-BBB');

    $csv = $this->actingAs(adminUser())->get('/tahseel/manual/panel/export')->assertOk()->streamedContent();

    expect($csv)->toContain('ORDER-AAA')->toContain("'=HYPERLINK")->not->toContain(',=HYPERLINK');
});

it('treats a wildcard in the search box as plain text', function () {
    toolsPayment('ORDER-AAA');

    $this->actingAs(adminUser())->get('/tahseel/manual/panel?q=%25')->assertOk()->assertDontSee('ORDER-AAA');
});

it('serves a payment history only to the panel', function () {
    $payment = toolsPayment('ORDER-1');

    $this->getJson('/tahseel/manual/panel/'.$payment->reference.'/history')->assertForbidden();
    $this->actingAs(otherUser())->getJson('/tahseel/manual/panel/'.$payment->reference.'/history')->assertForbidden();
    $this->actingAs(adminUser())->getJson('/tahseel/manual/panel/'.$payment->reference.'/history')
        ->assertOk()->assertJsonPath('events.0.event', 'opened');
});

it('has no search, export, status or audit unless they are turned on', function () {
    // The routes are registered at boot from config, so check the defaults the package ships.
    $defaults = require __DIR__.'/../../config/tahseel.php';
    $manual = $defaults['drivers']['manual'];

    expect($manual['status']['enabled'])->toBeFalse()
        ->and($manual['audit']['enabled'])->toBeFalse()
        ->and($manual['panel']['search'])->toBeFalse()
        ->and($manual['panel']['export'])->toBeFalse()
        ->and($manual)->not->toHaveKey('incoming');
});

it('searches an underscore or percent sign as plain text', function () {
    toolsPayment('ORDER_A1');
    toolsPayment('ORDERXA2');

    $this->actingAs(adminUser())->get('/tahseel/manual/panel?q=ORDER_A')->assertOk()->assertSee('ORDER_A1')->assertDontSee('ORDERXA2');
});

it('prunes receipts of decided payments older than the given age only', function () {
    Storage::fake('local');

    $decided = toolsPayment('ORDER-PRUNE-1');
    app(ManualPayments::class)->submitProof($decided->reference, 'PRUNE-1', UploadedFile::fake()->create('r1.jpg', 100, 'image/jpeg'));
    app(ManualPayments::class)->approve($decided->reference, 'user:1');
    $decided->refresh()->forceFill(['decided_at' => now()->subDays(40)])->save();
    $oldPath = $decided->proof_path;

    $recent = toolsPayment('ORDER-PRUNE-2');
    app(ManualPayments::class)->submitProof($recent->reference, 'PRUNE-2', UploadedFile::fake()->create('r2.jpg', 100, 'image/jpeg'));
    app(ManualPayments::class)->approve($recent->reference, 'user:1');
    $recent->refresh();
    $recentPath = $recent->proof_path;

    $open = toolsPayment('ORDER-PRUNE-3');
    app(ManualPayments::class)->submitProof($open->reference, 'PRUNE-3', UploadedFile::fake()->create('r3.jpg', 100, 'image/jpeg'));
    $open->refresh()->forceFill(['decided_at' => now()->subDays(40)])->save();
    $openPath = $open->proof_path;

    $this->artisan('tahseel:manual:prune-proofs', ['--days' => 30])
        ->assertExitCode(0)
        ->expectsOutputToContain('Pruned 1 receipt');

    expect(Storage::disk('local')->exists($oldPath))->toBeFalse()
        ->and($decided->refresh()->proof_path)->toBeNull()
        ->and(Storage::disk('local')->exists($recentPath))->toBeTrue()
        ->and($recent->refresh()->proof_path)->toBe($recentPath)
        ->and(Storage::disk('local')->exists($openPath))->toBeTrue()
        ->and($open->refresh()->proof_path)->toBe($openPath);
});

it('refuses a non-positive prune age', function () {
    $this->artisan('tahseel:manual:prune-proofs', ['--days' => 0])->assertExitCode(1);
});

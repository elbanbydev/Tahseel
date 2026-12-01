<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentPending;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Exceptions\DuplicateTransferReferenceException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Http\Middleware\AuthorizeManualPanel;
use Tahseel\Models\ManualPayment;
use Tahseel\Support\InstaPayLink;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
});

function ruleRequest(string $reference, string $amount, ?string $method = null): ManualPayment
{
    $request = PaymentRequest::make($reference, Money::of($amount, 'EGP'), new Customer(firstName: 'A', lastName: 'B', phone: '01000000001', email: 'a@example.com'));
    $session = Tahseel::createPayment($method === null ? $request : $request->withMethod($method), 'manual');

    return ManualPayment::query()->where('reference', $session->paymentReference)->sole();
}

it('lets one transfer reference settle one payment only', function () {
    $first = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $second = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');

    app(ManualPayments::class)->submitProof($first->reference, '777');

    expect(fn () => app(ManualPayments::class)->submitProof($second->reference, '777'))
        ->toThrow(DuplicateTransferReferenceException::class);

    expect($first->refresh()->transfer_reference)->toBe('777')
        ->and($second->refresh()->transfer_reference)->toBeNull();
});

it('lets the same customer correct their own reference', function () {
    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');

    app(ManualPayments::class)->submitProof($payment->reference, '111');
    app(ManualPayments::class)->submitProof($payment->reference, '111');

    expect($payment->refresh()->transfer_reference)->toBe('111');
});

it('answers 409 over HTTP when a reference is reused', function () {
    $first = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $second = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');

    $this->postJson('/tahseel/manual/'.$first->reference.'/proof', ['transfer_reference' => '555'])->assertOk();
    $this->postJson('/tahseel/manual/'.$second->reference.'/proof', ['transfer_reference' => '555'])->assertStatus(409);
});

it('enforces per-method amount limits', function () {
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.min_minor', 1000);
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.max_minor', 50000);

    expect(fn () => ruleRequest('ORDER-1', '5.00', 'vodafone_cash'))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => ruleRequest('ORDER-2', '600.00', 'vodafone_cash'))->toThrow(InvalidPaymentRequestException::class);

    expect(ruleRequest('ORDER-3', '100.00', 'vodafone_cash')->amount_minor)->toBe(10000);
});

it('expires overdue payments through the command and tells the app they failed', function () {
    $old = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $fresh = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');
    $old->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 1 manual payment.')->assertExitCode(0);

    expect($old->refresh()->status)->toBe(ManualPaymentStatus::Expired)
        ->and($fresh->refresh()->status)->toBe(ManualPaymentStatus::Pending);

    Event::assertDispatchedTimes(PaymentFailed::class, 1);

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 0 manual payments.');
});

it('accepts only a strict InstaPay link', function (string $link, ?string $canonical) {
    expect(InstaPayLink::canonical($link))->toBe($canonical);
})->with([
    'plain' => ['https://ipn.eg/S/ahmed.elbanby', 'https://ipn.eg/S/ahmed.elbanby'],
    'trailing slash and spaces' => ['  https://ipn.eg/S/abc/ ', 'https://ipn.eg/S/abc'],
    'http' => ['http://ipn.eg/S/abc', null],
    'lookalike host' => ['https://ipn.eg.evil.example/S/abc', null],
    'user info trick' => ['https://ipn.eg@evil.example/S/abc', null],
    'port' => ['https://ipn.eg:8443/S/abc', null],
    'other path' => ['https://ipn.eg/X/abc', null],
    'query smuggling in handle' => ['https://ipn.eg/S/abc?next=http://evil', 'https://ipn.eg/S/abc'],
    'not a url' => ['ipn.eg/S/abc', null],
]);

it('does not expire a payment whose customer already sent proof, unless told to', function () {
    $waiting = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($waiting->reference, 'R-1');
    $waiting->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 0 manual payments.');
    expect($waiting->refresh()->status)->toBe(ManualPaymentStatus::AwaitingReview);

    config()->set('tahseel.drivers.manual.expire_awaiting_review', true);
    app()->forgetInstance(ManualPayments::class);

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 1 manual payment.');
});

it('lets a human approve a payment with proof after its window, but not an unanswered one', function () {
    $waiting = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $silent = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($waiting->reference, 'R-1');
    $waiting->forceFill(['expires_at' => now()->subMinute()])->save();
    $silent->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(app(ManualPayments::class)->approve($waiting->reference, 'user:1')['changed'])->toBeTrue();

    expect(fn () => app(ManualPayments::class)->approve($silent->reference, 'user:1'))
        ->toThrow(ManualPaymentClosedException::class);
});

it('treats references that differ only in case or spacing as the same receipt', function () {
    $first = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $second = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');

    app(ManualPayments::class)->submitProof($first->reference, ' ab  12 ');

    expect(fn () => app(ManualPayments::class)->submitProof($second->reference, 'AB 12'))
        ->toThrow(DuplicateTransferReferenceException::class)
        ->and($first->refresh()->transfer_reference)->toBe('AB 12');
});

it('stores no upload for a submission it refuses as a duplicate', function () {
    Storage::fake('local');

    $first = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $second = ruleRequest('ORDER-2', '300.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($first->reference, '999');

    expect(fn () => app(ManualPayments::class)->submitProof($second->reference, '999', UploadedFile::fake()->image('p.png')))
        ->toThrow(DuplicateTransferReferenceException::class);

    expect(Storage::disk('local')->allFiles('tahseel/proofs/'.$second->reference))->toBe([]);
});

it('still raises the payment event when the audit write fails', function () {
    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    Schema::drop('tahseel_manual_events');

    expect(app(ManualPayments::class)->approve($payment->reference, 'user:1')['changed'])->toBeTrue();

    Event::assertDispatched(PaymentSucceeded::class);
});

it('stores no upload for a submission that arrives after the window closed', function () {
    Storage::fake('local');

    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    $payment->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(fn () => app(ManualPayments::class)->submitProof($payment->reference, '555', UploadedFile::fake()->image('p.png')))
        ->toThrow(ManualPaymentClosedException::class)
        ->and($payment->refresh()->status)->toBe(ManualPaymentStatus::Pending);

    expect(Storage::disk('local')->allFiles('tahseel/proofs/'.$payment->reference))->toBe([]);
});

it('deletes the replaced screenshot when a customer submits a new one', function () {
    Storage::fake('local');

    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($payment->reference, '555', UploadedFile::fake()->image('first.png'));
    $old = $payment->refresh()->proof_path;

    app(ManualPayments::class)->submitProof($payment->reference, '555', UploadedFile::fake()->image('second.png'));

    expect($payment->refresh()->proof_path)->not->toBe($old)
        ->and(Storage::disk('local')->exists($old))->toBeFalse()
        ->and(Storage::disk('local')->exists($payment->proof_path))->toBeTrue();
});

it('reopens a rejected payment with its proof back to review, and the application hears it', function () {
    config()->set('tahseel.drivers.manual.audit.enabled', true);
    Event::fake([PaymentPending::class, PaymentSucceeded::class]);

    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($payment->reference, 'R-9');
    app(ManualPayments::class)->reject($payment->reference, 'user:1');

    $result = app(ManualPayments::class)->reopen($payment->reference, 'user:1', 'customer sent the right receipt');

    expect($result['changed'])->toBeTrue()
        ->and($result['payment']->status)->toBe(ManualPaymentStatus::AwaitingReview)
        ->and($result['payment']->transfer_reference)->toBe('R-9')
        ->and($result['payment']->decided_at)->toBeNull();

    Event::assertDispatchedTimes(PaymentPending::class, 1);

    expect(DB::table('tahseel_manual_events')->where('payment_reference', $payment->reference)->where('event', 'reopened')->exists())->toBeTrue();

    app(ManualPayments::class)->approve($payment->reference, 'user:2');
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('reopens an expired payment with a fresh window', function () {
    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->expire($payment->reference);

    $result = app(ManualPayments::class)->reopen($payment->reference, 'user:1');

    expect($result['payment']->status)->toBe(ManualPaymentStatus::Pending)
        ->and($result['payment']->expires_at->isFuture())->toBeTrue();
});

it('never reopens an approved payment', function () {
    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->approve($payment->reference, 'user:1');

    expect(fn () => app(ManualPayments::class)->reopen($payment->reference, 'user:1'))
        ->toThrow(ManualPaymentClosedException::class);
});

it('lets the panel approve a payment whose receipt arrived before the window closed', function () {
    $this->withoutMiddleware(AuthorizeManualPanel::class);

    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->submitProof($payment->reference, 'R-7');
    $payment->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->post(route('tahseel.manual.panel.approve', ['reference' => $payment->reference]))
        ->assertRedirect();

    expect($payment->refresh()->status)->toBe(ManualPaymentStatus::Approved);
});

it('reopens a rejected payment from the panel', function () {
    $this->withoutMiddleware(AuthorizeManualPanel::class);

    $payment = ruleRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(ManualPayments::class)->reject($payment->reference, 'user:1');

    $this->post(route('tahseel.manual.panel.reopen', ['reference' => $payment->reference]), ['note' => 'second look'])
        ->assertRedirect();

    expect($payment->refresh()->status)->toBe(ManualPaymentStatus::Pending);
});

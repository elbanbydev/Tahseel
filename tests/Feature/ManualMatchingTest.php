<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Exceptions\DuplicateTransferReferenceException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Gateways\Manual\PatternTransferParser;
use Tahseel\Gateways\Manual\TransferMatcher;
use Tahseel\Gateways\Manual\TransferParser;
use Tahseel\Models\ManualPayment;
use Tahseel\Support\InstaPayLink;

uses(RefreshDatabase::class);

// The pattern below is SYNTHETIC. It is written for these tests and is not the
// wording of any real wallet or bank text.
const SYNTHETIC_PATTERN = '/received (?<amount>[\d,.]+) EGP from (?<sender>[A-Za-z ]+) ref (?<receipt>\d+)/u';

beforeEach(function () {
    Event::fake([PaymentSucceeded::class, PaymentFailed::class]);

    config()->set('tahseel.drivers.manual.incoming', [
        'enabled' => true,
        'secret' => 'forwarder-secret',
        'path' => 'tahseel/manual/incoming',
        'middleware' => [],
        'tolerance_seconds' => 300,
        'auto_approve' => false,
        'patterns' => [['regex' => SYNTHETIC_PATTERN, 'method' => 'vodafone_cash']],
        'ignore' => ['/verification code/i'],
    ]);
    app()->forgetInstance(TransferMatcher::class);
    app()->forgetInstance(TransferParser::class);
});

function matchRequest(string $reference, string $amount, ?string $method = null): ManualPayment
{
    $request = PaymentRequest::make($reference, Money::of($amount, 'EGP'), new Customer(firstName: 'A', lastName: 'B', phone: '01000000001', email: 'a@example.com'));
    $session = Tahseel::createPayment($method === null ? $request : $request->withMethod($method), 'manual');

    return ManualPayment::query()->where('reference', $session->paymentReference)->sole();
}

function textFor(string $amount, string $receipt = '123456789012'): string
{
    return "You received {$amount} EGP from Some Sender ref {$receipt}";
}

function signedPost(string $body, ?int $time = null, string $secret = 'forwarder-secret')
{
    $time ??= time();
    $signature = hash_hmac('sha256', $time.'.'.$body, $secret);

    return test()->call('POST', '/tahseel/manual/incoming', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_TAHSEEL_TIMESTAMP' => (string) $time,
        'HTTP_X_TAHSEEL_SIGNATURE' => $signature,
    ], $body);
}

it('parses Arabic-Indic digits and thousands separators with a supplied pattern', function () {
    $parser = new PatternTransferParser([['regex' => SYNTHETIC_PATTERN]]);

    $transfer = $parser->parse('You received ١٬٢٥٠٫٥٠ EGP from Some Sender ref ١٢٣٤٥');

    expect($transfer->amountMinor)->toBe(125050)
        ->and($transfer->receiptNumber)->toBe('12345')
        ->and($transfer->sender)->toBe('Some Sender');
});

it('reads nothing when no pattern is configured, instead of guessing', function () {
    expect((new PatternTransferParser([]))->parse(textFor('250.00')))->toBeNull();
});

it('drops one-time codes before any pattern runs', function () {
    $parser = new PatternTransferParser([['regex' => SYNTHETIC_PATTERN]], ['/verification code/i']);

    expect($parser->parse('Your verification code: received 5 EGP from X ref 1'))->toBeNull();
});

it('matches a transfer to the one open payment waiting for that amount and holds it for review', function () {
    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    $result = app(TransferMatcher::class)->handle(textFor('250.00'));

    expect($result)->toBe(['outcome' => 'matched', 'reference' => $payment->reference]);

    $payment->refresh();

    expect($payment->status)->toBe(ManualPaymentStatus::AwaitingReview)
        ->and($payment->receipt_number)->toBe('123456789012')
        ->and($payment->matched_via)->toBe('sms');

    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('approves on a match only when the merchant turned auto-approve on', function () {
    config()->set('tahseel.drivers.manual.incoming.auto_approve', true);
    app()->forgetInstance(TransferMatcher::class);

    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    $result = app(TransferMatcher::class)->handle(textFor('250.00'));

    expect($result['outcome'])->toBe('approved')
        ->and($payment->refresh()->status)->toBe(ManualPaymentStatus::Approved)
        ->and($payment->decided_by)->toBe('sms-matcher');

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('never settles when two open payments wait for the same amount', function () {
    matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    matchRequest('ORDER-2', '250.00', 'vodafone_cash');

    expect(app(TransferMatcher::class)->handle(textFor('250.00'))['outcome'])->toBe('ambiguous');
    expect(ManualPayment::query()->where('status', 'awaiting_review')->count())->toBe(0);
});

it('records no match for an amount nobody is waiting for', function () {
    matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    expect(app(TransferMatcher::class)->handle(textFor('251.00'))['outcome'])->toBe('no_match');
});

it('handles the same forwarded text once', function () {
    matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    $matcher = app(TransferMatcher::class);

    expect($matcher->handle(textFor('250.00'))['outcome'])->toBe('matched')
        ->and($matcher->handle(textFor('250.00'))['outcome'])->toBe('duplicate');
});

it('lets one receipt number settle one payment only', function () {
    matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    matchRequest('ORDER-2', '300.00', 'vodafone_cash');

    $matcher = app(TransferMatcher::class);

    expect($matcher->handle(textFor('250.00', '777'))['outcome'])->toBe('matched')
        ->and($matcher->handle(textFor('300.00', '777'))['outcome'])->toBe('duplicate_receipt');
});

it('rejects a customer proof that reuses a receipt already attached elsewhere', function () {
    $first = matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    $second = matchRequest('ORDER-2', '300.00', 'vodafone_cash');

    app(TransferMatcher::class)->handle(textFor('250.00', '777'));

    expect(fn () => app(ManualPayments::class)->submitProof($second->reference, '777'))
        ->toThrow(DuplicateTransferReferenceException::class);

    expect($first->refresh()->receipt_number)->toBe('777');
});

it('ignores an expired payment when matching', function () {
    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    $payment->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(app(TransferMatcher::class)->handle(textFor('250.00'))['outcome'])->toBe('no_match');
});

it('does not log the text itself, only a fingerprint and the fields read', function () {
    matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    app(TransferMatcher::class)->handle(textFor('250.00', '555'));

    $row = (array) DB::table('tahseel_manual_incoming')->sole();

    expect(array_keys($row))->not->toContain('text', 'body')
        ->and(json_encode($row))->not->toContain('Some Sender ref')
        ->and($row['receipt_number'])->toBe('555');
});

it('adds a unique tag to the amount when the method opts in, and matches on it', function () {
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.unique_amount', ['enabled' => true, 'max_offset_minor' => 99]);

    $a = matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    $b = matchRequest('ORDER-2', '250.00', 'vodafone_cash');

    expect($a->amount_minor)->toBe(25000)
        ->and($a->payableMinor())->toBeGreaterThan(25000)->toBeLessThanOrEqual(25099)
        ->and($b->payableMinor())->not->toBe($a->payableMinor());

    $amount = sprintf('%d.%02d', intdiv($b->payableMinor(), 100), $b->payableMinor() % 100);

    expect(app(TransferMatcher::class)->handle(textFor($amount))['reference'])->toBe($b->reference);

    // the event for the order still carries the order amount, not the tagged one
    app(ManualPayments::class)->approve($b->reference, 'admin');
    Event::assertDispatched(PaymentSucceeded::class, static fn ($e) => $e->event->amount->minor === 25000);
});

it('leaves the amount alone by default', function () {
    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    expect($payment->payable_minor)->toBeNull()->and($payment->payableMinor())->toBe(25000);
});

it('enforces per-method amount limits', function () {
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.min_minor', 1000);
    config()->set('tahseel.drivers.manual.methods.vodafone_cash.max_minor', 50000);

    expect(fn () => matchRequest('ORDER-1', '5.00', 'vodafone_cash'))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => matchRequest('ORDER-2', '600.00', 'vodafone_cash'))->toThrow(InvalidPaymentRequestException::class);

    expect(matchRequest('ORDER-3', '100.00', 'vodafone_cash')->amount_minor)->toBe(10000);
});

it('expires overdue payments through the command and tells the app they failed', function () {
    $old = matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    $fresh = matchRequest('ORDER-2', '300.00', 'vodafone_cash');
    $old->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 1 manual payment.')->assertExitCode(0);

    expect($old->refresh()->status)->toBe(ManualPaymentStatus::Expired)
        ->and($fresh->refresh()->status)->toBe(ManualPaymentStatus::Pending);

    Event::assertDispatchedTimes(PaymentFailed::class, 1);

    $this->artisan('tahseel:manual:expire')->expectsOutput('Expired 0 manual payments.');
});

it('accepts a correctly signed forwarded text over HTTP', function () {
    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');

    signedPost(json_encode(['text' => textFor('250.00')]))
        ->assertOk()
        ->assertExactJson(['outcome' => 'matched']);

    expect($payment->refresh()->status)->toBe(ManualPaymentStatus::AwaitingReview);
});

it('refuses a forwarded text with a bad signature, a stale timestamp or no secret configured', function () {
    $payment = matchRequest('ORDER-1', '250.00', 'vodafone_cash');
    $body = json_encode(['text' => textFor('250.00')]);

    signedPost($body, secret: 'wrong')->assertStatus(401);
    signedPost($body, time() - 3600)->assertStatus(401);

    $this->call('POST', '/tahseel/manual/incoming', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);

    expect($payment->refresh()->status)->toBe(ManualPaymentStatus::Pending);
});

it('validates the forwarded body after the signature', function () {
    signedPost(json_encode(['text' => '']))->assertStatus(422);
    signedPost(json_encode(['text' => 'x', 'method' => 'Bad Method!']))->assertStatus(422);
    signedPost('not json')->assertStatus(422);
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

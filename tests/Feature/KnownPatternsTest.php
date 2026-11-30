<?php

declare(strict_types=1);

use Tahseel\Gateways\Manual\KnownPatterns;
use Tahseel\Gateways\Manual\PatternTransferParser;

// Every text below keeps the wording of the public sample named beside it, with
// invented names, numbers and amounts. They show the pattern reads that wording;
// they do not show that a phone receives it.

function presetParser(string $name): PatternTransferParser
{
    return new PatternTransferParser(KnownPatterns::select([$name]), KnownPatterns::ignore());
}

it('reads the Vodafone Cash Arabic wording', function () {
    $text = "تم استلام مبلغ 2700.00 جنيه من رقم 01000000001 المسجل بإسم Test Sender على رقم محفظتك 01000000002.\nرصيدك الحالي: 2724.51 جنيه\nتاريخ العملية: 17:36 26-07-27\nرقم العملية: 022100000001\nتابع كل مصروفاتك http://vf.eg/vfcash";

    $transfer = presetParser('vodafone_cash_ar')->parse($text);

    expect($transfer->amountMinor)->toBe(270000)
        ->and($transfer->sender)->toBe('Test Sender')
        ->and($transfer->receiptNumber)->toBe('022100000001')
        ->and($transfer->method)->toBe('vodafone_cash');
});

it('reads the Vodafone Cash wording with Arabic digits and no sender name', function () {
    $transfer = presetParser('vodafone_cash_ar')->parse('تم استلام مبلغ ٢٥٠.٥٠ جنيه من رقم ٠١٠٠٠٠٠٠٠٠٠١ رقم العملية: ٠٢٢١٠٠٠٠٠٠٠٠٢');

    expect($transfer->amountMinor)->toBe(25050)->and($transfer->receiptNumber)->toBe('0221000000002');
});

it('never reads an outgoing Vodafone Cash text, a code or a balance as a deposit', function () {
    $parser = presetParser('vodafone_cash_ar');

    expect($parser->parse('تم تحويل مبلغ 500.00 جنيه الى رقم 01000000001 بنجاح. رصيدك الحالي: 10.00 جنيه'))->toBeNull()
        ->and($parser->parse('رمز التحقق الخاص بك هو 654321. لا تشاركه مع احد'))->toBeNull()
        ->and($parser->parse('رصيدك الحالي: 2724.51 جنيه'))->toBeNull();
});

it('reads the e& money and Orange Cash wording', function () {
    $e = presetParser('e_and_money_ar')->parse('تم إستلام مبلغ 200.00 ج.م من رقم 01000000001 المسجل باسم TEST SENDER بنجاح. رصيد محفظتك الحالى 429.90 ج.م.');
    $o = presetParser('orange_cash_ar')->parse("تم إستلام عملية تحويل أموال بمبلغ 150.00 جنيه من TEST SENDER، رصيدك الحالي 366.22 جنيه. رقم المعاملة 1900000001\nعرض");

    expect($e->amountMinor)->toBe(20000)->and($e->sender)->toBe('TEST SENDER')
        ->and($o->amountMinor)->toBe(15000)->and($o->receiptNumber)->toBe('1900000001')->and($o->sender)->toBe('TEST SENDER');
});

it('reads the low-confidence InstaPay bank wordings it was written from', function () {
    $ar = presetParser('instapay_nbe_ar')->parse('تم إضافة تحويل لحظي لبطاقتكم مسبقة الدفع بمبلغ 200.00 جم من TEST SENDER رقم مرجعي 501000000001');
    $en = presetParser('instapay_nbe_en')->parse('Instant transfer of 200.00 EGP received from TEST SENDER. Reference: 501000000002');

    expect($ar->amountMinor)->toBe(20000)->and($ar->receiptNumber)->toBe('501000000001')
        ->and($en->amountMinor)->toBe(20000)->and($en->receiptNumber)->toBe('501000000002');
});

it('says where every preset came from and how far to trust it', function () {
    foreach (KnownPatterns::all() as $preset) {
        expect($preset['source'])->toContain('https://')
            ->and($preset['confidence'])->toBeIn(['medium', 'low']);
    }
});

it('refuses an unknown preset name', function () {
    expect(fn () => KnownPatterns::select(['nope']))->toThrow(InvalidArgumentException::class);
});

it('lists the presets through artisan', function () {
    $this->artisan('tahseel:manual:patterns')->expectsOutputToContain('vodafone_cash_ar')->assertExitCode(0);
});

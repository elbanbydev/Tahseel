<?php

declare(strict_types=1);

use Tahseel\Data\Money;
use Tahseel\Exceptions\InvalidPaymentRequestException;

it('keeps amounts in the smallest currency unit', function () {
    expect(Money::minor(25050, 'EGP')->toMinor())->toBe(25050)
        ->and(Money::minor(25050, 'EGP')->toMajor())->toBe(250.5);
});

it('reads major units exactly, without float drift', function (int|float|string $input, int $expected) {
    expect(Money::of($input, 'EGP')->minor)->toBe($expected);
})->with([
    'integer' => [250, 25000],
    'one decimal' => ['19.9', 1990],
    'two decimals' => ['19.99', 1999],
    'float' => [0.1 + 0.2, 30],
    'zero' => [0, 0],
]);

it('rejects negative amounts', function () {
    new Money(-1);
})->throws(InvalidPaymentRequestException::class);

it('rejects currencies that are not ISO 4217 codes', function () {
    new Money(100, 'egp');
})->throws(InvalidPaymentRequestException::class);

it('refuses text that is not a number', function () {
    Money::of('12,50');
})->throws(InvalidPaymentRequestException::class);

it('formats for humans and for JSON', function () {
    $money = Money::minor(123450, 'EGP');

    expect($money->format())->toBe('1,234.50 EGP')
        ->and((string) $money)->toBe('1,234.50 EGP')
        ->and($money->jsonSerialize())->toBe(['amount' => 123450, 'currency' => 'EGP']);
});

it('compares amounts by value and currency', function () {
    expect(Money::minor(100)->equals(Money::minor(100)))->toBeTrue()
        ->and(Money::minor(100)->equals(Money::minor(100, 'USD')))->toBeFalse()
        ->and(Money::minor(100)->equals(Money::minor(101)))->toBeFalse();
});

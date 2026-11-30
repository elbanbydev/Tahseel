<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use Tahseel\Data\Money;
use Throwable;

/**
 * A parser driven entirely by patterns the application supplies.
 *
 * Tahseel ships no pattern for any wallet or bank. The wording of those texts
 * changes, and a guessed pattern would approve the wrong payment, so the
 * merchant adds a pattern written from a real text they received.
 *
 * Each pattern is a regular expression with a named group `amount`, and
 * optionally `receipt` and `sender`. A text that matches an `ignore` pattern
 * (a one-time code, a withdrawal) is dropped before any pattern is tried.
 */
final readonly class PatternTransferParser implements TransferParser
{
    /**
     * @param  list<array{regex: string, method?: string|null}>  $patterns
     * @param  list<string>  $ignore
     */
    public function __construct(private array $patterns, private array $ignore = []) {}

    public function parse(string $text, ?string $method = null): ?IncomingTransfer
    {
        $text = self::normalize($text);

        foreach ($this->ignore as $ignore) {
            if (@preg_match($ignore, $text) === 1) {
                return null;
            }
        }

        foreach ($this->patterns as $pattern) {
            $patternMethod = $pattern['method'] ?? null;

            if ($method !== null && $patternMethod !== null && $patternMethod !== $method) {
                continue;
            }

            if (@preg_match($pattern['regex'], $text, $found) !== 1 || ! isset($found['amount'])) {
                continue;
            }

            $amount = self::minor($found['amount']);

            if ($amount === null || $amount <= 0) {
                continue;
            }

            return new IncomingTransfer(
                amountMinor: $amount,
                receiptNumber: self::clean($found['receipt'] ?? null, 80),
                sender: self::clean($found['sender'] ?? null, 120),
                method: is_string($patternMethod) ? $patternMethod : $method,
            );
        }

        return null;
    }

    /**
     * Arabic-Indic digits become ASCII digits and whitespace is collapsed, so
     * one pattern reads both spellings.
     */
    public static function normalize(string $text): string
    {
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function minor(string $amount): ?int
    {
        $amount = str_replace(',', '', trim($amount));

        if (preg_match('/^\d+(\.\d{1,2})?$/', $amount) !== 1) {
            return null;
        }

        try {
            return Money::of($amount, 'EGP')->minor;
        } catch (Throwable) {
            return null;
        }
    }

    private static function clean(?string $value, int $max): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}

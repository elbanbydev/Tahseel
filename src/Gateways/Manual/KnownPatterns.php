<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use InvalidArgumentException;

/**
 * Optional patterns for incoming-transfer texts, each tied to a public source.
 *
 * Nothing here is switched on by default: a merchant names the presets they
 * want in `tahseel.drivers.manual.incoming.presets`. Every preset records
 * where its wording came from and how far to trust it. None was checked by
 * Tahseel against a text received on a real phone, so treat each one as a
 * starting point: put a real text of yours through `tahseel:manual:patterns`
 * output and the tests before you rely on it, and keep auto-approve off.
 *
 * Confidence:
 *  - medium: a full message published as a real sample in a public open-source
 *    project, and the field list agrees with the operator's own announcement.
 *  - low: a sample written in a code comment or a description, not a captured
 *    message, or from a single source with no second one.
 */
final class KnownPatterns
{
    private const AMOUNT = '(?<amount>[\d,]+(?:\.\d{1,2})?)';

    private const CURRENCY = '(?:جنيه|ج\.م|جم|EGP)';

    /**
     * @return array<string, array{regex: string, method: string, source: string, confidence: string, note: string}>
     */
    public static function all(): array
    {
        return [
            'vodafone_cash_ar' => [
                'regex' => '/^تم [اإ]ستلام مبلغ '.self::AMOUNT.' '.self::CURRENCY
                    .'(?: من رقم \d+)?(?: المسجل ب[اإ]سم (?<sender>.+?) على رقم محفظتك)?'
                    .'(?:.*? رقم العملية:? (?<receipt>\d{6,}))?/u',
                'method' => 'vodafone_cash',
                'source' => 'Sample in https://github.com/ashrafeldawody/Tahweel (packages/server/src/parsers/vodafone-cash.samples.json, MIT); field list matches Vodafone Egypt\'s April 2026 notice at https://www.fintechgate.net/219422',
                'confidence' => 'medium',
                'note' => 'Sender id seen in that project: vf-cash. Reads amount, sender name and the 10 to 14 digit operation number.',
            ],
            'vodafone_cash_en' => [
                'regex' => '/^You have received '.self::AMOUNT.' EGP from (?<sender>\d+)\.? Transaction ID: (?<receipt>\d+)/i',
                'method' => 'vodafone_cash',
                'source' => 'Code comment in https://github.com/Ziadtareks/paysync-gateway (TransactionParser.kt); placeholder numbers, not a captured message',
                'confidence' => 'low',
                'note' => 'English wording could not be confirmed from a second source.',
            ],
            'e_and_money_ar' => [
                'regex' => '/^تم [اإ]ستلام مبلغ '.self::AMOUNT.' '.self::CURRENCY.' من رقم \+?\d+ المسجل ب[اإ]سم ?(?<sender>.+?) بنجاح/u',
                'method' => 'e_and_money',
                'source' => 'Sample in https://github.com/ashrafeldawody/Tahweel (packages/server/src/parsers/etisalat-money.samples.json, MIT)',
                'confidence' => 'medium',
                'note' => 'No receipt number in this text, so matching relies on the amount alone. Needs a method named e_and_money in your config.',
            ],
            'orange_cash_ar' => [
                'regex' => '/^تم [اإ]ستلام عملية تحويل [اأ]موال بمبلغ '.self::AMOUNT.' '.self::CURRENCY
                    .' من (?<sender>.+?)(?: ،|،|,)(?: رصيدك الحالي [\d.,]+ '.self::CURRENCY.'\.?)? رقم المعاملة (?<receipt>\d+)/u',
                'method' => 'orange_cash',
                'source' => 'Sample in https://github.com/ashrafeldawody/Tahweel (packages/server/src/parsers/orange-cash.samples.json, MIT)',
                'confidence' => 'medium',
                'note' => 'Needs a method named orange_cash in your config.',
            ],
            'instapay_nbe_ar' => [
                'regex' => '/^تم [اإ]ضافة تحويل لحظي .*?بمبلغ '.self::AMOUNT.' '.self::CURRENCY.' من (?<sender>.+?) رقم مرجعي (?<receipt>\d+)/u',
                'method' => 'instapay',
                'source' => 'Code comment in https://github.com/Ziadtareks/paysync-gateway (TransactionParser.kt); the sample there is for a prepaid card at one bank',
                'confidence' => 'low',
                'note' => 'Banks word InstaPay credits differently. Check this against your own bank before use.',
            ],
            'instapay_nbe_en' => [
                'regex' => '/^Instant transfer of '.self::AMOUNT.' EGP received from (?<sender>.+?)\. Reference: (?<receipt>\d+)/i',
                'method' => 'instapay',
                'source' => 'Code comment in https://github.com/Ziadtareks/paysync-gateway (TransactionParser.kt)',
                'confidence' => 'low',
                'note' => 'Single source, written as an example. Check against your own bank.',
            ],
        ];
    }

    /**
     * Texts to drop before any pattern runs: one-time codes. Outgoing
     * transfers never match because every preset starts with the words for
     * "received".
     *
     * @return list<string>
     */
    public static function ignore(): array
    {
        return ['/رمز التحقق|كود التفعيل|verification code|\bOTP\b/iu'];
    }

    /**
     * @param  list<string>  $names
     * @return list<array{regex: string, method: string}>
     */
    public static function select(array $names): array
    {
        $all = self::all();
        $patterns = [];

        foreach ($names as $name) {
            if (! isset($all[$name])) {
                throw new InvalidArgumentException(sprintf('Unknown transfer pattern preset [%s]. Known: %s.', $name, implode(', ', array_keys($all))));
            }

            $patterns[] = ['regex' => $all[$name]['regex'], 'method' => $all[$name]['method']];
        }

        return $patterns;
    }
}

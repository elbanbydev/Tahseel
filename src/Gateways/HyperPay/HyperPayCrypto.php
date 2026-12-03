<?php

declare(strict_types=1);

namespace Tahseel\Gateways\HyperPay;

/**
 * Decrypts HyperPay webhook payloads.
 *
 * HyperPay encrypts every webhook body with AES-256-GCM: the 256-bit key is
 * the 64-character hex secret configured per webhook in the back office, the
 * IV arrives in the `X-Initialization-Vector` header and the authentication
 * tag in `X-Authentication-Tag`, all hex. The GCM tag is the authenticity
 * proof: a tampered body simply fails to decrypt.
 *
 * @see https://developer.peachpayments.com/docs/oppwa-guides-webhooks
 */
final class HyperPayCrypto
{
    /**
     * The decrypted JSON, or null when the key, IV, tag or body do not fit
     * together (a forged or corrupted delivery).
     */
    public static function decrypt(string $hexKey, string $hexIv, string $hexTag, string $hexBody): ?string
    {
        $key = self::bin($hexKey, 32);
        $iv = self::bin($hexIv, null);
        $tag = self::bin($hexTag, 16);
        $body = self::bin($hexBody, null);

        if ($key === null || $iv === null || $tag === null || $body === null) {
            return null;
        }

        $plain = openssl_decrypt($body, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return is_string($plain) ? $plain : null;
    }

    /**
     * Strict hex decode; $length pins the byte count when one is required.
     */
    private static function bin(string $hex, ?int $length): ?string
    {
        $hex = trim($hex);

        if ($hex === '' || preg_match('/\A[0-9a-fA-F]+\z/', $hex) !== 1 || strlen($hex) % 2 !== 0) {
            return null;
        }

        $bin = hex2bin($hex);

        if ($bin === false) {
            return null;
        }

        if ($length !== null && strlen($bin) !== $length) {
            return null;
        }

        return $bin;
    }
}

<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers\Manual;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tahseel\Gateways\Manual\TransferMatcher;

/**
 * Receives a "you received money" text forwarded from the merchant's own phone.
 *
 * Every request is signed: `X-Tahseel-Signature` is the hex HMAC-SHA256, keyed
 * with the shared secret, of `{X-Tahseel-Timestamp}.{raw body}`, and the
 * timestamp must be recent. The route is not registered at all unless a
 * secret is configured.
 */
final readonly class ManualIncomingController
{
    public function __construct(private TransferMatcher $matcher) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('tahseel.drivers.manual.incoming.secret', '');
        $tolerance = max(1, (int) config('tahseel.drivers.manual.incoming.tolerance_seconds', 300));

        $timestamp = (string) $request->header('X-Tahseel-Timestamp', '');
        $signature = (string) $request->header('X-Tahseel-Signature', '');

        $expected = $secret === '' ? '' : hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        if ($secret === ''
            || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > $tolerance
            || $signature === ''
            || ! hash_equals($expected, strtolower($signature))) {
            abort(401);
        }

        $body = json_decode($request->getContent(), true);

        $text = is_array($body) ? ($body['text'] ?? null) : null;
        $method = is_array($body) ? ($body['method'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;

        if (! is_string($text) || trim($text) === '' || mb_strlen($text) > 1000
            || ($method !== null && (! is_string($method) || preg_match('/^[a-z0-9_]{1,40}$/', $method) !== 1))
            || ($id !== null && (! is_string($id) || mb_strlen($id) > 100))) {
            return response()->json(['message' => 'Send JSON with a "text" up to 1000 characters, and optionally a "method" and an "id".'], 422);
        }

        $result = $this->matcher->handle($text, $method, $id);

        return response()->json(['outcome' => $result['outcome']]);
    }
}

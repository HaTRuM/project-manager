<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

/**
 * Identity signed by the client's backend: base64url(json) "." base64url(
 * HMAC-SHA256(json part, widget secret)). Payload: email (required), name,
 * external_id, exp (unix time, at most 1 hour ahead).
 */
final class WidgetIdentity
{
    /** @return array{email: string, name: ?string, external_id: ?string}|null */
    public static function verify(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$body, $sig] = $parts;

        $expected = self::b64(hash_hmac('sha256', $body, $secret, true));
        if (! hash_equals($expected, $sig)) {
            return null;
        }

        $payload = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
        if (! is_array($payload)) {
            return null;
        }

        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < time() || $exp > time() + 3600) {
            return null;
        }

        $email = filter_var($payload['email'] ?? null, FILTER_VALIDATE_EMAIL);
        if ($email === false) {
            return null;
        }

        return [
            'email' => (string) $email,
            'name' => isset($payload['name']) ? mb_substr((string) $payload['name'], 0, 255) : null,
            'external_id' => isset($payload['external_id']) ? mb_substr((string) $payload['external_id'], 0, 255) : null,
        ];
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}

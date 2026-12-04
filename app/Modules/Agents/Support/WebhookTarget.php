<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

/**
 * Guards agent webhooks against SSRF. AIMS shares its machine with other
 * services and a tailnet, so a webhook may only go to a public HTTPS host:
 * no loopback, private, link-local, CGNAT/Tailscale (100.64/10) or other
 * reserved address — checked on every resolved IP, at save time and again
 * right before each delivery (DNS can change in between).
 */
final class WebhookTarget
{
    /** Null when the URL is acceptable; otherwise the reason, in Spanish. */
    public static function problem(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return 'El webhook tiene que ser una URL https://.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'El webhook no puede llevar usuario ni contraseña en la URL.';
        }
        if (isset($parts['port']) && ! in_array((int) $parts['port'], [443, 8443], true)) {
            return 'El webhook solo puede usar el puerto 443 u 8443.';
        }

        $ips = self::resolve($parts['host']);
        if ($ips === []) {
            return 'No se puede resolver el dominio del webhook.';
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return 'El webhook apunta a una dirección interna o reservada; tiene que ser un servidor público.';
            }
        }

        return null;
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // CGNAT / Tailscale, not covered by the flags above.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            return ! ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }

        // IPv6: unique-local fc00::/7 is covered by NO_PRIV; also refuse IPv4-mapped.
        return ! str_starts_with(strtolower($ip), '::ffff:');
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $resolver = app()->bound('agents.dns') ? app('agents.dns') : null;
        if (is_callable($resolver)) {
            return $resolver($host);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(
            fn (array $r): ?string => $r['ip'] ?? $r['ipv6'] ?? null,
            $records,
        )));
    }
}

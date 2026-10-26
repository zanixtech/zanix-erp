<?php

namespace App\Webhooks;

use Closure;

/**
 * Webhook addresses must be public internet servers: never localhost or a
 * private network, so a webhook can't be used to reach the server itself
 * or its neighbours (SSRF). Checked when saved and again before sending.
 */
class UrlGuard
{
    /** @var Closure(string): list<string>|null resolves a host to IPs; replaceable in tests */
    public static ?Closure $resolver = null;

    /** Returns null when the URL is fine, else the reason. */
    public function problem(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if (! in_array($scheme, ['https', 'http'], true) || $host === '') {
            return __('Use a full web address starting with https://, for example https://shop.example.com/zanix-hook.');
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return __('Webhooks must go to a public internet address, not ":host".', ['host' => $host]);
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);
        if ($ips === []) {
            return __('":host" could not be found on the internet. Check the address.', ['host' => $host]);
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return __('Webhooks must go to a public internet address; ":host" points to a private or reserved address.', ['host' => $host]);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (static::$resolver) {
            return (static::$resolver)($host);
        }

        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ipv6'];
        }

        return array_values(array_unique($ips));
    }
}

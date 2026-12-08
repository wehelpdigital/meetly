<?php

namespace App\Support;

use Closure;

/**
 * Checks that a URL a customer typed (a webhook) points at the public
 * internet: https only, no user:password, no private, loopback, link-local or
 * reserved addresses (so Meetly's servers can't be aimed at their own cloud
 * metadata or internal network). check() resolves the host once; send the
 * request to the address it returns (pinned), so a DNS change between the
 * check and the call can't sneak an internal address in.
 */
final class PublicUrl
{
    /** @var (Closure(string): list<string>)|null tests swap DNS for a fixed answer */
    private static ?Closure $resolver = null;

    /**
     * @return array{ok: bool, error: ?string, host: ?string, port: int, ip: ?string}
     */
    public static function check(string $url): array
    {
        $fail = fn (string $error) => ['ok' => false, 'error' => $error, 'host' => null, 'port' => 443, 'ip' => null];
        $parts = parse_url(trim($url));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return $fail('Use a full https:// address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return $fail('Leave the user name and password out of the address.');
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return $fail('That address is not on the public internet.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            return $fail('We couldn’t find that address. Check it for typos.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $fail('That address is not on the public internet.');
            }
        }

        return ['ok' => true, 'error' => null, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** @param  (Closure(string): list<string>)|null  $resolver */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver) {
            return array_values((self::$resolver)($host));
        }
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (! empty($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }
}

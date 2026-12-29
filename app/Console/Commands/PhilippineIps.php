<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Writes app/Support/PhilippineIpRanges.php: the IPv4 and IPv6 addresses APNIC has given out in the
 * Philippines, read from its public delegated list. App\Support\Currency uses it to show peso prices to
 * visitors in the Philippines when the edge does not say their country. Run it now and then (new ranges
 * are rare) and commit the file; nothing is written on the server.
 */
#[Signature('meetly:ph-ips {--file= : Read a delegated list already downloaded instead of APNIC\'s}')]
#[Description('Prices: refresh the list of Philippine IP addresses (APNIC) that keeps peso prices for visitors there')]
class PhilippineIps extends Command
{
    public const SOURCE = 'https://ftp.apnic.net/stats/apnic/delegated-apnic-latest';

    public function handle(): int
    {
        $file = $this->option('file');
        $list = $file !== null ? @file_get_contents((string) $file) : $this->download();
        if (! is_string($list) || $list === '') {
            $this->error('The delegated list could not be read.');

            return self::FAILURE;
        }

        [$v4, $v6] = self::parse($list);
        if (count($v4) < 100 || count($v6) < 50) {
            $this->error('Too few Philippine ranges in that list ('.count($v4).' IPv4, '.count($v6).' IPv6): nothing was written.');

            return self::FAILURE;
        }

        file_put_contents(app_path('Support/PhilippineIpRanges.php'), self::code($v4, $v6, now()->toDateString()));
        $this->info('Written: '.count($v4).' IPv4 ranges and '.count($v6).' IPv6 networks.');

        return self::SUCCESS;
    }

    /**
     * The Philippine ranges in an APNIC delegated list: IPv4 as merged [first, last] integers, IPv6 as [hex, prefix].
     *
     * @return array{0: list<array{0: int, 1: int}>, 1: list<array{0: string, 1: int}>}
     */
    public static function parse(string $list): array
    {
        $v4 = [];
        $v6 = [];
        foreach (preg_split('/\R/', $list) as $line) {
            $field = explode('|', trim($line));
            if (count($field) < 7 || $field[1] !== 'PH' || ! in_array($field[6], ['allocated', 'assigned'], true)) {
                continue;
            }
            if ($field[2] === 'ipv4' && filter_var($field[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ctype_digit($field[4])) {
                $first = ip2long($field[3]);
                $v4[] = [$first, $first + (int) $field[4] - 1];
            } elseif ($field[2] === 'ipv6' && filter_var($field[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && ctype_digit($field[4]) && (int) $field[4] <= 128) {
                $v6[] = [bin2hex((string) inet_pton($field[3])), (int) $field[4]];
            }
        }

        usort($v4, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($v4 as [$first, $last]) {
            $end = count($merged) - 1;
            if ($end >= 0 && $first <= $merged[$end][1] + 1) {
                $merged[$end][1] = max($merged[$end][1], $last);
            } else {
                $merged[] = [$first, $last];
            }
        }
        usort($v6, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return [$merged, $v6];
    }

    private function download(): ?string
    {
        $response = Http::timeout(120)->get(self::SOURCE);

        return $response->successful() ? $response->body() : null;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $v4
     * @param  list<array{0: string, 1: int}>  $v6
     */
    private static function code(array $v4, array $v6, string $date): string
    {
        $rows = fn (array $ranges, callable $row): string => implode("\n", array_map(fn (array $r): string => '        '.$row($r).',', $ranges));

        return <<<PHP
<?php

namespace App\Support;

/**
 * The addresses APNIC has given out in the Philippines (its delegated list, {$date}).
 * Written by `php artisan meetly:ph-ips`: don't edit it by hand. Read by App\Support\Currency.
 */
final class PhilippineIpRanges
{
    /** @var list<array{0: int, 1: int}> IPv4: first and last address as integers, sorted, not overlapping */
    public const V4 = [
{$rows($v4, fn (array $r): string => '['.$r[0].', '.$r[1].']')}
    ];

    /** @var list<array{0: string, 1: int}> IPv6: the network address in hex and its prefix length */
    public const V6 = [
{$rows($v6, fn (array $r): string => "['".$r[0]."', ".$r[1].']')}
    ];
}

PHP;
    }
}

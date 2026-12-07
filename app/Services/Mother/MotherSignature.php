<?php

namespace App\Services\Mother;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The signature on every call between Meetly and DS AXIS (both directions;
 * DS AXIS has the twin, App\Services\Meetly\MeetlySignature):
 *
 *   Authorization: Bearer {secret}
 *   X-Meetly-Timestamp: {unix seconds}
 *   X-Meetly-Signature: lowercase hex HMAC-SHA256(secret, "{timestamp}.{canonical}")
 *
 * canonical = the raw JSON body; for a multipart request the `payload` form
 * field; for GET/DELETE "{METHOD} {path}" plus "?{q}" when there is a query
 * (q = top-level keys sorted, http_build_query RFC 3986).
 */
final class MotherSignature
{
    public const HEADER_TIMESTAMP = 'X-Meetly-Timestamp';

    public const HEADER_SIGNATURE = 'X-Meetly-Signature';

    public const USER_AGENT = 'Meetly/1.0';

    public static function sign(string $secret, int $timestamp, string $canonical): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$canonical, $secret);
    }

    /** Headers for a call Meetly makes. $path is what the receiver sees (/api/meetly/v1/...). */
    public static function headers(string $secret, string $method, string $path, ?string $body, array $query = [], ?int $timestamp = null): array
    {
        $timestamp ??= time();
        $method = strtoupper($method);
        $canonical = in_array($method, ['GET', 'DELETE', 'HEAD'], true)
            ? self::requestLine($method, $path, $query)
            : (string) $body;

        return [
            'Authorization' => 'Bearer '.$secret,
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => self::sign($secret, $timestamp, $canonical),
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'X-Meetly-Request-Id' => (string) Str::uuid(),
        ];
    }

    public static function requestLine(string $method, string $path, array $query = []): string
    {
        $line = strtoupper($method).' '.$path;

        return $query === [] ? $line : $line.'?'.self::query($query);
    }

    public static function query(array $params): string
    {
        ksort($params, SORT_STRING);

        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** The canonical string of a request Meetly received. */
    public static function canonical(Request $request): string
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'DELETE', 'HEAD'], true)) {
            $raw = $request->server->get('QUERY_STRING');
            $params = [];
            if (is_string($raw) && $raw !== '') {
                parse_str($raw, $params);
            }

            return self::requestLine($method, $request->getPathInfo(), is_array($params) ? $params : []);
        }

        if (str_contains(strtolower((string) $request->headers->get('Content-Type', '')), 'multipart/form-data')) {
            $payload = $request->request->get('payload');

            return is_string($payload) ? $payload : '';
        }

        return (string) $request->getContent();
    }

    /** Null when the request is genuinely from DS AXIS, else the reason it is refused. */
    public static function refusal(Request $request, ?string $secret, int $maxSkew = 300): ?string
    {
        $secret = trim((string) $secret);
        if ($secret === '') {
            return 'not_configured';
        }
        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals($secret, $given)) {
            return 'unauthorized';
        }
        $timestamp = (string) $request->headers->get(self::HEADER_TIMESTAMP, '');
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $maxSkew) {
            return 'stale_timestamp';
        }
        $signature = strtolower((string) $request->headers->get(self::HEADER_SIGNATURE, ''));
        if (! hash_equals(self::sign($secret, (int) $timestamp, self::canonical($request)), $signature)) {
            return 'bad_signature';
        }

        return null;
    }
}

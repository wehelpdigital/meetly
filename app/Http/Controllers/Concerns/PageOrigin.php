<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/** For uploads the host's browser sends to their Google Drive itself (CloudSave). */
trait PageOrigin
{
    /** The page's own address (scheme, host, port): Google lets that page send the chunks. */
    protected function origin(Request $request): string
    {
        $origin = (string) $request->headers->get('Origin');
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) === $request->getHost()) {
            return $origin;
        }
        $app = parse_url((string) config('app.url'));

        return ($app['scheme'] ?? 'https').'://'.($app['host'] ?? $request->getHost()).(isset($app['port']) ? ':'.$app['port'] : '');
    }
}

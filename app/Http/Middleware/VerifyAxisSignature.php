<?php

namespace App\Http\Middleware;

use App\Services\Mother\MotherSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * DS AXIS's door into Meetly (/api/axis/v1/*):
 *
 *   no MOTHER_API_TOKEN set               -> 503 not_configured
 *   bearer missing or wrong               -> 401 unauthorized
 *   X-Meetly-Timestamp off by > 300 s     -> 401 stale_timestamp
 *   X-Meetly-Signature does not match     -> 401 bad_signature
 */
class VerifyAxisSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $refusal = MotherSignature::refusal($request, config('meetly.mother.token'), (int) config('meetly.mother.max_skew', 300));

        if ($refusal !== null) {
            if ($refusal !== 'not_configured') {
                Log::warning('Refused a DS AXIS call: '.$refusal, ['path' => $request->path(), 'ip' => $request->ip()]);
            }

            return response()->json(
                ['ok' => false, 'error' => $refusal, 'message' => $refusal === 'not_configured' ? 'LemonJuice is not linked to DS AXIS yet (MOTHER_API_TOKEN).' : 'Unauthenticated.'],
                $refusal === 'not_configured' ? 503 : 401,
            );
        }

        return $next($request);
    }
}

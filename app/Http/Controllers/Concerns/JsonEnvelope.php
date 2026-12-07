<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;

/**
 * The JSON envelope the meeting / recording / library JavaScript expects
 * (same as DS AXIS's Studio): {success, message, data} or {success: false, message}.
 */
trait JsonEnvelope
{
    protected function ok(mixed $data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    protected function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}

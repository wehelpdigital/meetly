<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AccountActionException;
use App\Services\Admin\AccountActions;
use App\Services\Admin\AdminActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * DS AXIS → Meetly account actions (signed; direct calls, never stored as
 * events, so a password is never kept anywhere):
 *
 *   POST /api/axis/v1/clients/{ref}/password-reset-link  {by}
 *   POST /api/axis/v1/clients/{ref}/password             {by, password, notify}
 *   POST /api/axis/v1/clients/{ref}/sign-in-link         {by}
 *   POST /api/axis/v1/clients/{ref}/verify-email         {by}
 *   POST /api/axis/v1/clients/{ref}/admin                {by, make: bool}
 *   POST /api/axis/v1/clients/{ref}/delete               {by, confirmEmail}
 *
 * `by` = {name, email} of the DS AXIS staff member (kept in the audit log).
 * Answers {data: {ref, action, message, account}} or {message} with 4xx.
 */
class AxisAccountController extends Controller
{
    public const ACTIONS = ['password-reset-link', 'password', 'sign-in-link', 'verify-email', 'admin', 'delete'];

    public function __invoke(Request $request, AccountActions $actions, string $ref, string $action): JsonResponse
    {
        $user = User::findByAxisRef($ref);
        if (! $user) {
            return response()->json(['message' => 'No LemonJuice account has the ref "'.$ref.'".'], 404);
        }

        $validator = Validator::make($request->all(), [
            'by' => ['required', 'array'],
            'by.name' => ['required', 'string', 'max:120'],
            'by.email' => ['nullable', 'string', 'max:190'],
            'password' => $action === 'password' ? ['required', 'string', Password::min(8), 'max:200'] : ['prohibited'],
            'notify' => ['nullable', 'boolean'],
            'make' => $action === 'admin' ? ['required', 'boolean'] : ['nullable'],
            'confirmEmail' => $action === 'delete' ? ['required', 'string', 'max:190'] : ['nullable'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $by = AdminActor::axis((array) $request->input('by'), $request->ip());

        try {
            $message = match ($action) {
                'password-reset-link' => $actions->sendPasswordResetLink($user, $by),
                'password' => $actions->setPassword($user, (string) $request->input('password'), $request->boolean('notify'), $by),
                'sign-in-link' => $actions->sendSignInLink($user, $by),
                'verify-email' => $actions->verifyEmail($user, $by),
                'admin' => $actions->setAdmin($user, $request->boolean('make'), $by),
                'delete' => $actions->delete($user, (string) $request->input('confirmEmail'), $by),
            };
        } catch (AccountActionException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $user->refresh();

        return response()->json(['data' => [
            'ref' => $ref,
            'action' => $action,
            'message' => $message,
            'account' => self::account($user),
        ]]);
    }

    /**
     * What DS AXIS's Account card shows.
     *
     * @return array{isAdmin: bool, emailVerified: bool, deleted: bool}
     */
    public static function account(User $user): array
    {
        return [
            'isAdmin' => (bool) $user->is_admin,
            'emailVerified' => $user->hasVerifiedEmail(),
            'deleted' => str_ends_with((string) $user->email, '@meetly.invalid'),
        ];
    }
}

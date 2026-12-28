<?php

namespace App\Http\Controllers;

use App\Support\Theme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saves light, dark or system (App\Support\Theme): on the account when someone is signed in, and always in the
 * lj_theme cookie, so the public site and the sign-in pages look the same. The page's own script has already
 * changed the look; a form without script comes back to the page it was sent from.
 */
class ThemeController extends Controller
{
    public function __invoke(Request $request): JsonResponse|RedirectResponse
    {
        $theme = $request->validate(['theme' => ['required', 'string', Rule::in(Theme::CHOICES)]])['theme'];

        $request->user()?->update(['theme' => $theme]);

        $response = $request->expectsJson()
            ? response()->json(['theme' => $theme])
            : back()->with('status', 'Appearance saved.');

        return $response->withCookie(Theme::cookie($theme));
    }
}

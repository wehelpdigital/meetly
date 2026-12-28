<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Light, dark or the device's own setting (system), for every page that is not a dark tool.
 *
 * A signed-in account keeps its choice in users.theme; the lj_theme cookie carries it for guests and for the
 * public site, and is written whenever the choice is saved (it is not encrypted: the site's sun/moon button
 * reads and writes it before the server answers). Light is the default, so nobody's look changes until they
 * choose.
 *
 * A page's <html> element gets class "dark" when the choice is dark (`'dark' => Theme::isDark()` in its @class:
 * rendered by the server, so there is no flash) and data-theme="{{ Theme::choice() }}"; partials/head's script
 * adds "dark" for system when the device is dark, and follows the device when it changes. The dark tools (the
 * meeting room, Studio, the editors) leave both out and stay dark.
 */
final class Theme
{
    public const COOKIE = 'lj_theme';

    public const CHOICES = ['light', 'dark', 'system'];

    /** The choice for this visit: the account's, else the cookie's, else light. */
    public static function choice(?Request $request = null): string
    {
        $request ??= request();
        $user = $request->user();
        if ($user instanceof User && in_array($user->theme, self::CHOICES, true)) {
            return $user->theme;
        }

        return self::cookieChoice($request);
    }

    /** The cookie's choice alone, for pages that must not look up the account (error pages). */
    public static function cookieChoice(?Request $request = null): string
    {
        $cookie = ($request ?? request())->cookie(self::COOKIE);

        return in_array($cookie, self::CHOICES, true) ? $cookie : 'light';
    }

    /** Whether the server can already tell the page is dark (system is decided in the browser). */
    public static function isDark(?Request $request = null): bool
    {
        return self::choice($request) === 'dark';
    }

    /** The cookie that keeps a choice for a year (readable by the page's own script). */
    public static function cookie(string $choice): Cookie
    {
        return cookie(self::COOKIE, $choice, 60 * 24 * 365, httpOnly: false);
    }
}

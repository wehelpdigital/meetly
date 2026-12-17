<?php

namespace App\Support;

use App\Models\User;
use App\Services\Media\MediaStorage;

/**
 * The host's brand on the pages guests see before a meeting: the room's join
 * screen, the join / registration form, booking pages and the e-mails those
 * send. It is the Studio brand (Settings > Brand: name, tagline, logo, main and
 * accent colours) plus a colour theme and a page style, and it needs a paid
 * plan (PaidFeatures 'branding') with "Use on join pages" left on. Without it
 * the pages keep Meetly's look.
 *
 * The goodbye screen ("You left the meeting", "The meeting has ended") shows
 * the host's pick from Settings > Brand: their logo or one of GOODBYE_ICONS.
 * It needs the paid plan too, but not "Use on join pages".
 */
final class JoinBrand
{
    /** Ready-made colour themes: key => [name, main colour, accent colour]. */
    public const THEMES = [
        'meetly' => ['Meetly violet', '#6E5BFF', '#FF5C4D'],
        'ocean' => ['Ocean', '#0B6BCB', '#22C3B5'],
        'forest' => ['Forest', '#1F7A4D', '#E2A400'],
        'sunset' => ['Sunset', '#E8590C', '#7C3AED'],
        'rose' => ['Rose', '#D6336C', '#7048E8'],
        'clinic' => ['Clinic', '#0F766E', '#0EA5E9'],
        'royal' => ['Royal', '#3B2C8F', '#D4A017'],
        'midnight' => ['Midnight', '#1E293B', '#38BDF8'],
    ];

    /** How the guest pages look: light, dark, or a wash of the main colour. */
    public const STYLES = ['light' => 'Light', 'dark' => 'Dark', 'brand' => 'Brand colour'];

    /** Pictures for the goodbye screen: key => [name, Lucide icon]. 'door' is Meetly's own; 'logo' (the brand logo) is the other choice. */
    public const GOODBYE_ICONS = [
        'door' => ['Door', 'door-open'],
        'wave' => ['Wave', 'hand'],
        'handshake' => ['Handshake', 'handshake'],
        'heart' => ['Heart', 'heart'],
        'smile' => ['Smile', 'smile'],
        'thumbs' => ['Thumbs up', 'thumbs-up'],
        'star' => ['Star', 'star'],
        'sparkles' => ['Sparkles', 'sparkles'],
        'party' => ['Party', 'party-popper'],
        'check' => ['Done', 'circle-check'],
        'trophy' => ['Trophy', 'trophy'],
        'coffee' => ['Coffee', 'coffee'],
        'rocket' => ['Rocket', 'rocket'],
    ];

    /**
     * The brand for a host's guest pages, or null for Meetly's own look.
     *
     * @return array{name: string, tagline: ?string, logoUrl: ?string, primary: string, accent: string, primaryInk: string, accentInk: string, style: string}|null
     */
    public static function for(?User $owner): ?array
    {
        if (! $owner || ! PaidFeatures::allows($owner, 'branding')) {
            return null;
        }
        $brand = $owner->brandSettings();
        if (! $brand['joinPages']) {
            return null;
        }
        $primary = self::hex($brand['primary'], '#6E5BFF');
        $accent = self::hex($brand['accent'], '#FF5C4D');

        return [
            'name' => (string) ($brand['name'] ?: $owner->name),
            'tagline' => $brand['tagline'] ?: null,
            'logoUrl' => MediaStorage::assetUrl($brand['logoPath'] ?? null),
            'primary' => $primary,
            'accent' => $accent,
            'primaryInk' => self::inkOn($primary),
            'accentInk' => self::inkOn($accent),
            'style' => array_key_exists((string) $brand['pageStyle'], self::STYLES) ? (string) $brand['pageStyle'] : 'light',
        ];
    }

    /**
     * The picture on a host's goodbye screen, or null for Meetly's door (no paid plan, the door picked,
     * or the logo picked with no logo uploaded).
     *
     * @return array{icon: ?string, logoUrl: ?string, name: string}|null
     */
    public static function goodbye(?User $owner): ?array
    {
        if (! $owner || ! PaidFeatures::allows($owner, 'branding')) {
            return null;
        }
        $brand = $owner->brandSettings();
        $choice = (string) $brand['goodbye'];
        $name = (string) ($brand['name'] ?: $owner->name);

        if ($choice === 'logo') {
            $logoUrl = MediaStorage::assetUrl($brand['logoPath'] ?? null);

            return $logoUrl ? ['icon' => null, 'logoUrl' => $logoUrl, 'name' => $name] : null;
        }
        if ($choice === 'door' || ! isset(self::GOODBYE_ICONS[$choice])) {
            return null;
        }

        return ['icon' => self::GOODBYE_ICONS[$choice][1], 'logoUrl' => null, 'name' => $name];
    }

    /** White or near-black text, whichever reads better on $hex. */
    public static function inkOn(string $hex): string
    {
        [$r, $g, $b] = array_map(fn (string $pair) => hexdec($pair) / 255, str_split(ltrim(self::hex($hex, '#6E5BFF'), '#'), 2));
        $lin = fn (float $c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $luminance = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);

        return $luminance > 0.45 ? '#0F1024' : '#FFFFFF';
    }

    private static function hex(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtoupper($value) : $fallback;
    }
}

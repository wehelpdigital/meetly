<?php

namespace App\Services\Meet;

use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Support\JoinBrand;

/**
 * The looks the meeting room's Studio draws its lower thirds, cards, banner
 * and timer in (DS AXIS kept these as StudioTheme rows; Meetly builds them).
 * The first is the owner's own brand (Settings > Brand: colours, name,
 * logo); the rest are ready-made. Each is in the shape the Studio compositor
 * (studio-render.js) reads:
 *
 *   {id, key, name, colors: {primary, accent, text, card, cardText, label, labelText, stroke},
 *    headingFont, bodyFont, triviaLabel, radius, style: {card: glass|pop|arcade|pro, emoji,
 *    shadow, glow, cardOpacity, showLogo}, logoUrl}
 */
final class MeetThemes
{
    /** The fonts the room loads (Bunny Fonts, the same families as Google's). */
    public const FONTS = [
        'Plus Jakarta Sans', 'Inter', 'Poppins', 'Montserrat', 'Playfair Display', 'Bebas Neue', 'Fredoka', 'Lilita One',
    ];

    /** More fonts for texts in the video editor, after FONTS. */
    public const EDITOR_FONTS = [
        'Roboto', 'Open Sans', 'Oswald', 'Raleway', 'Space Grotesk', 'Anton', 'Archivo Black', 'Abril Fatface', 'Righteous', 'Bangers', 'Luckiest Guy',
        'Lobster', 'Pacifico', 'Caveat', 'Dancing Script', 'Permanent Marker', 'Press Start 2P', 'Courier Prime', 'Instrument Sans', 'Nunito Sans', 'Nunito',
    ];

    /** @return array<int, array> */
    public static function forOwner(?User $owner): array
    {
        $brand = $owner ? $owner->brandSettings() : ['name' => 'LemonJuice', 'primary' => '#FFD43B', 'accent' => '#E67700', 'logoPath' => null];
        $primary = self::hex($brand['primary'] ?? null, '#FFD43B');
        $accent = self::hex($brand['accent'] ?? null, '#E67700');
        $logo = MediaStorage::assetUrl($brand['logoPath'] ?? null);

        return [
            self::theme(1, 'brand', 'Your brand', [
                'primary' => $primary, 'accent' => $accent, 'text' => JoinBrand::inkOn($primary), 'card' => '#ffffff', 'cardText' => '#1c1d16',
                'label' => $accent, 'labelText' => JoinBrand::inkOn($accent), 'stroke' => '#1c1d16',
            ], 'Plus Jakarta Sans', 'Plus Jakarta Sans', 26, ['card' => 'glass', 'emoji' => '✨', 'shadow' => true, 'cardOpacity' => 0.96, 'showLogo' => (bool) $logo], $logo),
            self::theme(2, 'meetly', 'LemonJuice', [
                'primary' => '#FFD43B', 'accent' => '#E67700', 'text' => '#1c1d16', 'card' => '#ffffff', 'cardText' => '#1c1d16',
                'label' => '#B35800', 'labelText' => '#ffffff', 'stroke' => '#1c1d16',
            ], 'Plus Jakarta Sans', 'Inter', 24, ['card' => 'pro', 'emoji' => '🍋', 'shadow' => true, 'cardOpacity' => 1]),
            self::theme(3, 'midnight', 'Midnight', [
                'primary' => '#1f2240', 'accent' => '#22d3ee', 'text' => '#ffffff', 'card' => '#0f1024', 'cardText' => '#ffffff',
                'label' => '#22d3ee', 'labelText' => '#0f1024', 'stroke' => '#090a1a',
            ], 'Montserrat', 'Inter', 18, ['card' => 'glass', 'emoji' => '🌙', 'shadow' => true, 'glow' => true, 'cardOpacity' => 0.92]),
            self::theme(4, 'fiesta', 'Fiesta', [
                'primary' => '#f97316', 'accent' => '#facc15', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#1c1832',
                'label' => '#ec4899', 'labelText' => '#ffffff', 'stroke' => '#1c1832',
            ], 'Lilita One', 'Fredoka', 22, ['card' => 'pop', 'emoji' => '🎉', 'shadow' => true, 'cardOpacity' => 1]),
            self::theme(5, 'forest', 'Forest', [
                'primary' => '#15803d', 'accent' => '#facc15', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#14281d',
                'label' => '#15803d', 'labelText' => '#ffffff', 'stroke' => '#14281d',
            ], 'Poppins', 'Poppins', 28, ['card' => 'glass', 'emoji' => '🌿', 'shadow' => true, 'cardOpacity' => 0.96]),
            self::theme(6, 'newsroom', 'Newsroom', [
                'primary' => '#b91c1c', 'accent' => '#f8fafc', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#111827',
                'label' => '#b91c1c', 'labelText' => '#ffffff', 'stroke' => '#111827',
            ], 'Bebas Neue', 'Inter', 6, ['card' => 'pro', 'emoji' => '📰', 'shadow' => true, 'cardOpacity' => 1]),
            self::theme(7, 'arcade', 'Arcade', [
                'primary' => '#3c77e5', 'accent' => '#ffbe1a', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#1c1832',
                'label' => '#fe5a94', 'labelText' => '#ffffff', 'stroke' => '#1c1832',
            ], 'Lilita One', 'Fredoka', 18, ['card' => 'arcade', 'emoji' => '🎮', 'shadow' => true, 'cardOpacity' => 1]),
            self::theme(8, 'elegant', 'Elegant', [
                'primary' => '#0f1024', 'accent' => '#d4af37', 'text' => '#ffffff', 'card' => '#fffdf7', 'cardText' => '#0f1024',
                'label' => '#d4af37', 'labelText' => '#0f1024', 'stroke' => '#0f1024',
            ], 'Playfair Display', 'Inter', 14, ['card' => 'pro', 'emoji' => '🥂', 'shadow' => true, 'cardOpacity' => 1]),
        ];
    }

    /**
     * The Bunny Fonts stylesheet for every theme font.
     *
     * @param  list<string>  $more  other fonts to load too
     */
    public static function fontsUrl(array $more = []): string
    {
        $families = array_map(fn (string $f) => strtolower(str_replace(' ', '-', $f)).':400,600,700,800', [...self::FONTS, ...$more]);

        return 'https://fonts.bunny.net/css?family='.implode('|', $families).'&display=swap';
    }

    private static function theme(int $id, string $key, string $name, array $colors, string $heading, string $body, int $radius, array $style, ?string $logo = null): array
    {
        return [
            'id' => $id,
            'key' => $key,
            'name' => $name,
            'colors' => $colors,
            'headingFont' => $heading,
            'bodyFont' => $body,
            'triviaLabel' => 'DID YOU KNOW?',
            'radius' => $radius,
            'style' => $style,
            'logoUrl' => $logo,
        ];
    }

    private static function hex(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : $fallback;
    }
}

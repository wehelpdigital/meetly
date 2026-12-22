<?php

namespace App\Services\Decks;

use Illuminate\Support\Facades\Cache;

/**
 * The icons a deck's slides can show: every Lucide icon (the same set as the
 * app's own icons, from mallardduck/blade-lucide-icons), as the drawing inside
 * its 24 × 24 <svg>. The deck editor lists them; a picked one is copied into
 * the slide (its "svg"), so the stage never needs this list.
 */
final class DeckIcons
{
    /** @return array<string, string> name => the shapes inside its <svg> */
    public static function all(): array
    {
        $dir = base_path('vendor/mallardduck/blade-lucide-icons/resources/svg/icons');
        $files = is_dir($dir) ? (glob($dir.'/*.svg') ?: []) : [];

        return Cache::remember('deck-icons:'.count($files), now()->addDay(), function () use ($files): array {
            $out = [];
            foreach ($files as $file) {
                $inner = self::inner((string) @file_get_contents($file));
                if ($inner !== null) {
                    $out[basename($file, '.svg')] = $inner;
                }
            }
            ksort($out);

            return $out;
        });
    }

    /** The plain shapes inside an icon's <svg>, on one line (null when it has anything else). */
    public static function inner(string $svg): ?string
    {
        $inner = trim((string) preg_replace(['/^.*?<svg[^>]*>/s', '/<\/svg>.*$/s', '/\s+/'], ['', '', ' '], $svg));
        $inner = (string) preg_replace('/\s*\/>\s*/', '/>', $inner);

        return $inner !== '' && DeckDocument::plainSvg($inner) ? $inner : null;
    }
}

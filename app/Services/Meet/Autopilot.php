<?php

namespace App\Services\Meet;

use App\Models\MeetRoom;
use App\Models\Product;
use App\Services\Selling\Products;
use Illuminate\Support\Collection;

/**
 * A pre-recorded webinar on auto-pilot (paid plans, with pre-recorded webinars): products, calls to action,
 * comments and banners come onto the screen at set moments of its video, so nobody has to be there to press
 * Show. The owner sets them on the webinar's page (Auto-pilot tab); meet_rooms.autopilot keeps the list.
 *
 *   cue  {id, k: product|cta|comment|banner, at (seconds into the video), dur (seconds), ...its own}
 *        product  pid (one of the owner's products), style, look, anim, pos, size, showStock, stockAnim,
 *                 sale (a limited-time price, with a countdown to the cue's end)
 *        cta      t: subscribe|like|comment|follow|website|custom, title, sub, handle, url, icon, look, pos, size
 *        comment  name, body, src: youtube|facebook|meetly (its badge), style, look, anim, pos, size
 *        banner   text, mode: bar|ticker
 *
 * The audience's pages get every cue in the feed once (RecordedWebinars::feed: `cues`, products filled in with
 * their picture, price (and the one before a discount), button words, link and stock) and show each at its
 * moment of the video, the same for everyone; a person who comes in late sees whatever is on at that time.
 * The owner's own page draws them on its stage too, so Record and Go live take them in (meet-autopilot.js).
 * Clicks go through /go/{token} and codes typed in the chat are answered, as in a live webinar.
 */
final class Autopilot
{
    public const MAX_CUES = 60;

    public const KINDS = ['product', 'cta', 'comment', 'banner'];

    /** The choices of the room's pages (meet-onscreen.js, meet-products.js, meet-comments.js, meet-cta.js). */
    public const ANIMS = ['slide', 'rise', 'pop', 'fade', 'drop', 'flip', 'zoom', 'spin', 'swing', 'elastic', 'glide', 'unfold', 'tilt', 'roll'];

    public const BADGE_ANIMS = ['pulse', 'bounce', 'shake', 'glow', 'flash', 'heartbeat', 'wiggle', 'swing', 'float', 'spin', 'stamp', 'zoom', 'rainbow', 'jelly', 'still'];

    public const LOOKS = ['light', 'dark', 'brand'];

    public const POS = ['br', 'bl', 'bc', 'tr', 'tl', 'tc', 'c'];

    public const SIZES = ['s', 'm', 'l'];

    public const PRODUCT_STYLES = ['card', 'banner', 'tag'];

    public const COMMENT_STYLES = ['card', 'bubble', 'strip'];

    public const COMMENT_SOURCES = ['youtube', 'facebook', 'meetly'];

    public const CTA_TYPES = ['subscribe', 'like', 'comment', 'follow', 'website', 'custom'];

    public const BANNER_MODES = ['bar', 'ticker'];

    /** How long one may stay (seconds); a call to action stays 5 to 30 (meet-cta.js). */
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 1800;

    /**
     * The cues as the owner sent them, made safe: unknown kinds, products not theirs and moments past the end of
     * the video are left out; every choice falls back to its default. Sorted by their moment.
     *
     * @param  array<mixed>  $input
     * @return list<array<string, mixed>>
     */
    public static function clean(array $input, MeetRoom $room): array
    {
        $length = max(1, (int) $room->videoSeconds);
        $mine = Product::where('user_id', $room->usersId)->pluck('id')->flip();
        $out = [];
        $ids = [];
        foreach (array_slice(array_values($input), 0, self::MAX_CUES) as $i => $cue) {
            if (! is_array($cue) || ! in_array($cue['k'] ?? null, self::KINDS, true)) {
                continue;
            }
            $id = preg_match('/^[A-Za-z0-9_-]{1,20}$/', (string) ($cue['id'] ?? '')) ? (string) $cue['id'] : 'c'.($i + 1);
            while (isset($ids[$id])) {
                $id .= 'x';
            }
            $at = round(max(0, min($length - 1, (float) ($cue['at'] ?? 0))), 1);
            $kind = (string) $cue['k'];
            $max = $kind === 'cta' ? 30 : self::MAX_SECONDS;
            $min = $kind === 'cta' ? 5 : self::MIN_SECONDS;
            $one = ['id' => $id, 'k' => $kind, 'at' => $at, 'dur' => (int) max($min, min($max, (int) ($cue['dur'] ?? 15)))];
            $one += match ($kind) {
                'product' => self::product($cue, $mine),
                'cta' => self::cta($cue),
                'comment' => self::comment($cue),
                'banner' => self::banner($cue),
            };
            if (($kind === 'product' && ! $one['pid']) || ($kind === 'comment' && $one['body'] === '') || ($kind === 'banner' && $one['text'] === '')) {
                continue;
            }
            $ids[$id] = true;
            $out[] = $one;
        }
        usort($out, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $out;
    }

    /**
     * The cues as the pages draw them: products filled in with what the screen shows (a product deleted since
     * is left out). An empty list when there are none, or the owner's plan no longer has them.
     *
     * @return list<array<string, mixed>>
     */
    public static function forPages(MeetRoom $room): array
    {
        $cues = is_array($room->autopilot) ? $room->autopilot : [];
        if (! $cues || ! Products::allowed($room->owner)) {
            return [];
        }
        $products = Product::where('user_id', $room->usersId)->whereIn('id', array_filter(array_column($cues, 'pid')))->get()->keyBy('id');
        $out = [];
        foreach ($cues as $cue) {
            if (($cue['k'] ?? null) !== 'product') {
                $out[] = $cue;

                continue;
            }
            $p = $products->get((int) ($cue['pid'] ?? 0));
            if (! $p) {
                continue;
            }
            $client = $p->toClient();
            $out[] = $cue + [
                'name' => mb_substr((string) $p->name, 0, 120),
                'price' => $p->price ? mb_substr((string) $p->price, 0, 40) : '',
                'was' => $p->old_price ? mb_substr((string) $p->old_price, 0, 40) : '',
                'pct' => $p->show_percent !== false ? 1 : 0,
                'btn' => $p->buttonText(),
                'desc' => $p->description ? mb_substr((string) $p->description, 0, 300) : '',
                'code' => (string) ($p->code ?? ''),
                'img' => $client['image'] ?? '',
                'url' => $p->goUrl(['r' => $room->code]),
                'short' => $client['short'],
                'stock' => $p->stock,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $cue
     * @param  Collection<int, int>  $mine  the owner's product ids, as keys
     * @return array<string, mixed>
     */
    private static function product(array $cue, Collection $mine): array
    {
        $pid = (int) ($cue['pid'] ?? 0);

        return [
            'pid' => $mine->has($pid) ? $pid : 0,
            'style' => self::pick($cue['style'] ?? null, self::PRODUCT_STYLES),
            'look' => self::pick($cue['look'] ?? null, self::LOOKS),
            'anim' => self::pick($cue['anim'] ?? null, self::ANIMS),
            'pos' => self::pick($cue['pos'] ?? null, self::POS),
            'size' => self::pick($cue['size'] ?? null, self::SIZES, 'm'),
            'showStock' => ($cue['showStock'] ?? 1) ? 1 : 0,
            'stockAnim' => self::pick($cue['stockAnim'] ?? null, self::BADGE_ANIMS),
            'sale' => self::text($cue['sale'] ?? '', 40),
        ];
    }

    /**
     * @param  array<string, mixed>  $cue
     * @return array<string, mixed>
     */
    private static function cta(array $cue): array
    {
        $t = self::pick($cue['t'] ?? null, self::CTA_TYPES);

        return [
            't' => $t,
            'title' => self::text($cue['title'] ?? '', 80),
            'sub' => self::text($cue['sub'] ?? '', 120),
            'handle' => self::text($cue['handle'] ?? '', 40),
            'url' => self::text($cue['url'] ?? '', 80),
            'icon' => mb_substr(trim((string) ($cue['icon'] ?? '')), 0, 8),
            'look' => self::pick($cue['look'] ?? null, self::LOOKS),
            'pos' => self::pick($cue['pos'] ?? null, self::POS, in_array($t, ['follow'], true) ? 'br' : 'bl'),
            'size' => self::pick($cue['size'] ?? null, self::SIZES, 'm'),
        ];
    }

    /**
     * @param  array<string, mixed>  $cue
     * @return array<string, mixed>
     */
    private static function comment(array $cue): array
    {
        return [
            'name' => self::text($cue['name'] ?? '', 60) ?: 'Viewer',
            'body' => self::text($cue['body'] ?? '', 300),
            'src' => self::pick($cue['src'] ?? null, self::COMMENT_SOURCES, 'meetly'),
            'style' => self::pick($cue['style'] ?? null, self::COMMENT_STYLES),
            'look' => self::pick($cue['look'] ?? null, self::LOOKS),
            'anim' => self::pick($cue['anim'] ?? null, self::ANIMS, 'rise'),
            'pos' => self::pick($cue['pos'] ?? null, self::POS, 'bl'),
            'size' => self::pick($cue['size'] ?? null, self::SIZES, 'm'),
        ];
    }

    /**
     * @param  array<string, mixed>  $cue
     * @return array<string, mixed>
     */
    private static function banner(array $cue): array
    {
        return ['text' => self::text($cue['text'] ?? '', 140), 'mode' => self::pick($cue['mode'] ?? null, self::BANNER_MODES)];
    }

    /** @param  list<string>  $allowed */
    private static function pick(mixed $value, array $allowed, ?string $default = null): string
    {
        return in_array($value, $allowed, true) ? (string) $value : ($default ?? $allowed[0]);
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim(strip_tags((string) $value)), 0, $max) : '';
    }
}

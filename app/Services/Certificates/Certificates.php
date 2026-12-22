<?php

namespace App\Services\Certificates;

use App\Mail\CertificateMail;
use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Support\MeetTime;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Certificates of attendance (every plan): the designs the account makes in
 * the builder, and the certificates given with them.
 *
 * A design is a page (papers below, portrait or landscape, or a custom size)
 * with a background colour or picture, a frame (CertificateArt), three
 * colours (c1 main, c2 accent, c3 soft), a font, and up to MAX_ELEMENTS
 * elements placed in fractions of the page (x, y, w, h from the top left):
 *
 *   text       tx (with merge fields: {name} {first_name} {event} {date} {minutes} {hours} {host} {brand} {code} {link} {year}),
 *              font, size (pt), color, weight, italic, align l|c|r, upper, ls (letter spacing, em), lh (line height);
 *              a text shrinks to fit its box
 *   image      a picture the owner uploaded (path in their media), fit contain|cover, rad (mm), op
 *   logo       the account's brand logo
 *   signature  a signature picture (optional), a line, the name and the role under it
 *   seal       a drawn seal (CertificateArt::SEALS) with a short text on it
 *   shape      rect | circle | pill: fill, stroke, sw (mm), rad (mm), op
 *   line       color, sw (mm), style solid|dashed|dotted
 *
 * Every element may be turned (rot, degrees). Sizes are in mm and pt of the printed page, so it prints true.
 *
 * Given automatically (meet:certificates): once a session of a room that gives them has ended (and not been
 * picked up again for RESUME_GRACE minutes), every guest who stayed long enough in it (at least N minutes, or
 * N% of the time it ran; hosts and co-hosts don't count) and has a name gets one, one per person per meeting per
 * day; those with an e-mail (their registration, or their Meetly account) get it by e-mail when the host asks.
 */
final class Certificates
{
    /** Portrait sizes in mm. */
    public const PAPERS = [
        'a4' => ['A4', 210, 297],
        'letter' => ['Letter (8.5 × 11 in, short bond)', 215.9, 279.4],
        'long' => ['Long bond (8.5 × 13 in)', 215.9, 330.2],
        'legal' => ['Legal (8.5 × 14 in)', 215.9, 355.6],
        'a3' => ['A3', 297, 420],
        'a5' => ['A5', 148, 210],
        'a6' => ['A6', 105, 148],
        'b4' => ['B4', 250, 353],
        'b5' => ['B5', 176, 250],
        'tabloid' => ['Tabloid / Ledger (11 × 17 in)', 279.4, 431.8],
        'halfletter' => ['Half Letter (5.5 × 8.5 in)', 139.7, 215.9],
        'executive' => ['Executive (7.25 × 10.5 in)', 184.2, 266.7],
        'square' => ['Square (210 × 210 mm)', 210, 210],
        'custom' => ['Custom size', 0, 0],
    ];

    /** key => [name, CSS family, Bunny Fonts family with its weights]. */
    public const FONTS = [
        'jakarta' => ['Plus Jakarta Sans', "'Plus Jakarta Sans', system-ui, sans-serif", 'plus-jakarta-sans:400,600,700,800'],
        'montserrat' => ['Montserrat', "'Montserrat', sans-serif", 'montserrat:400,600,700,800'],
        'poppins' => ['Poppins', "'Poppins', sans-serif", 'poppins:400,600,700,800'],
        'oswald' => ['Oswald', "'Oswald', sans-serif", 'oswald:400,600,700'],
        'playfair' => ['Playfair Display', "'Playfair Display', Georgia, serif", 'playfair-display:400,700,800,400i'],
        'cinzel' => ['Cinzel', "'Cinzel', Georgia, serif", 'cinzel:400,600,700'],
        'cormorant' => ['Cormorant Garamond', "'Cormorant Garamond', Georgia, serif", 'cormorant-garamond:500,600,700,500i'],
        'lora' => ['Lora', "'Lora', Georgia, serif", 'lora:400,600,700,400i'],
        'merriweather' => ['Merriweather', "'Merriweather', Georgia, serif", 'merriweather:400,700,400i'],
        'greatvibes' => ['Great Vibes', "'Great Vibes', cursive", 'great-vibes:400'],
        'alexbrush' => ['Alex Brush', "'Alex Brush', cursive", 'alex-brush:400'],
        'dancing' => ['Dancing Script', "'Dancing Script', cursive", 'dancing-script:400,600,700'],
    ];

    public const TYPES = ['text', 'image', 'logo', 'signature', 'seal', 'shape', 'line'];

    public const MERGE_FIELDS = [
        'name' => 'Their name',
        'first_name' => 'First name',
        'event' => 'Meeting or webinar',
        'date' => 'The date',
        'minutes' => 'Minutes they stayed',
        'hours' => 'Time they stayed',
        'host' => 'Your name',
        'brand' => 'Brand name',
        'code' => 'Certificate code',
        'link' => 'Check-it link',
        'year' => 'Year',
    ];

    public const RULES = ['minutes', 'percent'];

    public const MAX_ELEMENTS = 40;

    /** A custom page is this many mm on each side, at least and at most. */
    public const MIN_MM = 50;

    public const MAX_MM = 600;

    /** A session that ended is left this many minutes before its certificates go (the host may come back in). */
    public const RESUME_GRACE = 3;

    /** Sessions that ended longer ago than this are never picked up by themselves. */
    public const LOOK_BACK_DAYS = 3;

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    /**
     * The page's size in mm, [width, height].
     *
     * @return array{0: float, 1: float}
     */
    public static function size(string $paper, string $orientation, ?float $width = null, ?float $height = null): array
    {
        if ($paper === 'custom') {
            $w = round(max(self::MIN_MM, min(self::MAX_MM, (float) $width)), 1);
            $h = round(max(self::MIN_MM, min(self::MAX_MM, (float) $height)), 1);

            return [$w, $h];
        }
        [, $short, $long] = self::PAPERS[$paper] ?? self::PAPERS['a4'];

        return $orientation === 'portrait' ? [(float) $short, (float) $long] : [(float) $long, (float) $short];
    }

    /** "A4 · landscape", "Custom · 200 × 150 mm". */
    public static function paperLabel(CertificateDesign $design): string
    {
        if ($design->paper === 'custom') {
            return 'Custom · '.rtrim(rtrim(number_format($design->width_mm, 1), '0'), '.').' × '.rtrim(rtrim(number_format($design->height_mm, 1), '0'), '.').' mm';
        }

        return explode(' (', self::PAPERS[$design->paper][0] ?? 'A4')[0].' · '.$design->orientation;
    }

    /** The Bunny Fonts stylesheet for every certificate font. */
    public static function fontsUrl(): string
    {
        return 'https://fonts.bunny.net/css?family='.implode('|', array_column(self::FONTS, 2)).'&display=swap';
    }

    /**
     * A design from the builder, made safe: known keys and types, numbers in range, colours as #rrggbb, pictures only
     * from the owner's own media.
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    public static function normalize(array $design, int $userId): array
    {
        $color = fn ($v, string $or) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $or;
        $font = fn ($v, string $or) => is_string($v) && isset(self::FONTS[$v]) ? $v : $or;
        $page = [
            'bg' => $color($design['bg'] ?? null, '#ffffff'),
            'bgImage' => self::ownPath($design['bgImage'] ?? null, $userId),
            'bgDim' => self::num($design['bgDim'] ?? 0, 0, 0.9, 2),
            'frame' => self::pick($design['frame'] ?? null, array_keys(CertificateArt::FRAMES), 'none'),
            'c1' => $color($design['c1'] ?? null, '#1f2a44'),
            'c2' => $color($design['c2'] ?? null, '#c9a227'),
            'c3' => $color($design['c3'] ?? null, '#f3ecd8'),
            'font' => $font($design['font'] ?? null, 'jakarta'),
        ];
        $elements = [];
        $ids = [];
        foreach (array_slice(array_values(array_filter((array) ($design['elements'] ?? []), 'is_array')), 0, self::MAX_ELEMENTS) as $i => $el) {
            $t = self::pick($el['t'] ?? null, self::TYPES, null);
            if (! $t) {
                continue;
            }
            $id = is_string($el['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $el['id']) && ! isset($ids[$el['id']]) ? $el['id'] : 'e'.$i.Str::lower(Str::random(4));
            $ids[$id] = true;
            $base = [
                'id' => $id,
                't' => $t,
                'x' => self::num($el['x'] ?? 0.1, -0.5, 1.5),
                'y' => self::num($el['y'] ?? 0.1, -0.5, 1.5),
                'w' => self::num($el['w'] ?? 0.3, 0.005, 2),
                'h' => self::num($el['h'] ?? 0.1, 0.002, 2),
                'rot' => self::num($el['rot'] ?? 0, -180, 180, 1),
                'lock' => (bool) ($el['lock'] ?? false),
            ];
            $text = fn ($v, int $max) => mb_substr(str_replace("\r", '', is_scalar($v) ? (string) $v : ''), 0, $max);
            $elements[] = $base + match ($t) {
                'text' => [
                    'tx' => $text($el['tx'] ?? '', 500),
                    'font' => $font($el['font'] ?? null, $page['font']),
                    'size' => self::num($el['size'] ?? 14, 4, 160, 1),
                    'color' => $color($el['color'] ?? null, '#111827'),
                    'weight' => self::pick((int) ($el['weight'] ?? 400), [400, 600, 700, 800], 400),
                    'italic' => (bool) ($el['italic'] ?? false),
                    'align' => self::pick($el['align'] ?? null, ['l', 'c', 'r'], 'c'),
                    'upper' => (bool) ($el['upper'] ?? false),
                    'ls' => self::num($el['ls'] ?? 0, -0.1, 1, 2),
                    'lh' => self::num($el['lh'] ?? 1.25, 0.8, 3, 2),
                ],
                'image' => [
                    'src' => self::ownPath($el['src'] ?? null, $userId),
                    'fit' => ($el['fit'] ?? 'contain') === 'cover' ? 'cover' : 'contain',
                    'rad' => self::num($el['rad'] ?? 0, 0, 100, 1),
                    'op' => self::num($el['op'] ?? 1, 0.05, 1, 2),
                ],
                'logo' => [
                    'op' => self::num($el['op'] ?? 1, 0.05, 1, 2),
                ],
                'signature' => [
                    'src' => self::ownPath($el['src'] ?? null, $userId),
                    'name' => $text($el['name'] ?? '', 80),
                    'role' => $text($el['role'] ?? '', 80),
                    'font' => $font($el['font'] ?? null, $page['font']),
                    'color' => $color($el['color'] ?? null, '#111827'),
                    'line' => $color($el['line'] ?? null, '#111827'),
                    'size' => self::num($el['size'] ?? 11, 5, 40, 1),
                ],
                'seal' => [
                    'style' => self::pick($el['style'] ?? null, array_keys(CertificateArt::SEALS), 'rosette'),
                    'tx' => $text($el['tx'] ?? '', 40),
                    'color' => $color($el['color'] ?? null, '#ffffff'),
                    'size' => self::num($el['size'] ?? 8, 4, 40, 1),
                    'font' => $font($el['font'] ?? null, 'cinzel'),
                ],
                'shape' => [
                    'shape' => self::pick($el['shape'] ?? null, ['rect', 'circle', 'pill'], 'rect'),
                    'fill' => ($el['fill'] ?? '') === 'none' ? 'none' : $color($el['fill'] ?? null, '#e5e7eb'),
                    'stroke' => ($el['stroke'] ?? 'none') === 'none' ? 'none' : $color($el['stroke'] ?? null, '#111827'),
                    'sw' => self::num($el['sw'] ?? 0, 0, 20, 1),
                    'rad' => self::num($el['rad'] ?? 0, 0, 100, 1),
                    'op' => self::num($el['op'] ?? 1, 0.05, 1, 2),
                ],
                'line' => [
                    'color' => $color($el['color'] ?? null, '#111827'),
                    'sw' => self::num($el['sw'] ?? 0.5, 0.1, 10, 2),
                    'style' => self::pick($el['style'] ?? null, ['solid', 'dashed', 'dotted'], 'solid'),
                ],
            };
        }

        return $page + ['elements' => $elements];
    }

    /**
     * $value when it is one of $allowed, else $default.
     *
     * @param  list<mixed>  $allowed
     */
    private static function pick(mixed $value, array $allowed, mixed $default): mixed
    {
        return in_array($value, $allowed, true) ? $value : $default;
    }

    /** A media path of the owner's own (pictures they uploaded for certificates, or their brand), or null. */
    private static function ownPath(mixed $path, int $userId): ?string
    {
        return is_string($path) && preg_match('#^media/'.$userId.'/[A-Za-z0-9/_-]+\.(png|jpe?g|webp)$#', $path) && ! str_contains($path, '..') ? $path : null;
    }

    private static function num(mixed $value, float $min, float $max, int $decimals = 4): float
    {
        return round(max($min, min($max, is_numeric($value) ? (float) $value : $min)), $decimals);
    }

    // ------------------------------------------------------------------
    // Merge fields and drawing
    // ------------------------------------------------------------------

    /**
     * What each merge field says on one certificate.
     *
     * @return array<string, string>
     */
    public static function values(Certificate $certificate): array
    {
        $owner = $certificate->user;
        $minutes = (int) $certificate->minutes;

        return [
            'name' => (string) $certificate->name,
            'first_name' => explode(' ', trim((string) $certificate->name))[0] ?? '',
            'event' => (string) $certificate->event,
            'date' => $certificate->held_on->format('F j, Y'),
            'minutes' => (string) $minutes,
            'hours' => self::duration($minutes),
            'host' => (string) ($owner?->name ?? ''),
            'brand' => (string) (($owner?->brandSettings()['name'] ?? null) ?: ($owner?->name ?? '')),
            'code' => (string) $certificate->code,
            'link' => $certificate->url(),
            'year' => $certificate->held_on->format('Y'),
        ];
    }

    /**
     * Made-up values for a preview in the builder.
     *
     * @return array<string, string>
     */
    public static function sampleValues(User $owner): array
    {
        $today = now(MeetTime::HOME);

        return [
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'event' => 'Online Selling 101',
            'date' => $today->format('F j, Y'),
            'minutes' => '90',
            'hours' => self::duration(90),
            'host' => (string) $owner->name,
            'brand' => (string) ($owner->brandSettings()['name'] ?: $owner->name),
            'code' => 'SAMP-LE12-3456',
            'link' => route('certificates.show', 'SAMP-LE12-3456'),
            'year' => $today->format('Y'),
        ];
    }

    /** 45 → "45 minutes", 90 → "1 hour 30 minutes". */
    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        $parts = array_filter([$h ? $h.' '.($h === 1 ? 'hour' : 'hours') : null, $m || ! $h ? $m.' '.($m === 1 ? 'minute' : 'minutes') : null]);

        return implode(' ', $parts);
    }

    /**
     * $text with its merge fields filled in (plain text; the sheet escapes it).
     *
     * @param  array<string, string>  $values
     */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', fn (array $m) => $values[$m[1]] ?? $m[0], $text);
    }

    /**
     * Everything the sheet partial needs to draw one page: its size, colours, frame and elements with their styles.
     *
     * @param  array<string, mixed>  $page  a design's page() or a certificate's snapshot
     * @param  array<string, string>  $values
     * @return array{w: float, h: float, style: string, frame: string, elements: list<array{style: string, kind: string, html: string}>}
     */
    public static function sheet(array $page, array $values): array
    {
        $w = (float) ($page['w'] ?? 297);
        $h = (float) ($page['h'] ?? 210);
        $url = fn (?string $path) => $path ? MediaStorage::assetUrl($path) : null;
        $bgImage = $url($page['bgImage'] ?? null);
        $style = '--w:'.$w.';--h:'.$h.';--bg:'.$page['bg'].';--c1:'.$page['c1'].';--c2:'.$page['c2'].';--c3:'.$page['c3']
            .';width:calc(var(--u)*'.$w.');height:calc(var(--u)*'.$h.');background-color:'.$page['bg'].';font-family:'.self::FONTS[$page['font']][1];
        if ($bgImage) {
            $dim = (float) ($page['bgDim'] ?? 0);
            $style .= ';background-image:'.($dim > 0 ? 'linear-gradient(rgba(255,255,255,'.$dim.'),rgba(255,255,255,'.$dim.')),' : '').'url(\''.e($bgImage).'\');background-size:cover;background-position:center';
        }
        $logo = $url($page['logo'] ?? null);
        $mm = fn (float $v) => 'calc(var(--u)*'.round($v, 3).')';
        $pt = fn (float $v) => $mm($v * 0.3528);

        $elements = [];
        foreach ((array) ($page['elements'] ?? []) as $el) {
            $box = 'left:'.round($el['x'] * 100, 3).'%;top:'.round($el['y'] * 100, 3).'%;width:'.round($el['w'] * 100, 3).'%;height:'.round($el['h'] * 100, 3).'%'
                .($el['rot'] ? ';transform:rotate('.$el['rot'].'deg)' : '');
            [$kind, $css, $html] = match ($el['t']) {
                'text' => ['text', ';font-family:'.self::FONTS[$el['font']][1].';font-size:'.$pt($el['size']).';color:'.$el['color'].';font-weight:'.$el['weight']
                    .($el['italic'] ? ';font-style:italic' : '').';text-align:'.['l' => 'left', 'c' => 'center', 'r' => 'right'][$el['align']]
                    .';align-items:'.['l' => 'flex-start', 'c' => 'center', 'r' => 'flex-end'][$el['align']]
                    .($el['upper'] ? ';text-transform:uppercase' : '').';letter-spacing:'.$el['ls'].'em;line-height:'.$el['lh'],
                    nl2br(e(self::fill($el['tx'], $values)), false)],
                'image' => ['image', ';opacity:'.$el['op'],
                    ($src = $url($el['src'])) ? '<img src="'.e($src).'" alt="" style="width:100%;height:100%;object-fit:'.$el['fit'].';border-radius:'.$mm($el['rad']).'">' : ''],
                'logo' => ['image', ';opacity:'.$el['op'], $logo ? '<img src="'.e($logo).'" alt="" style="width:100%;height:100%;object-fit:contain">' : ''],
                'signature' => ['signature', ';color:'.$el['color'].';font-family:'.self::FONTS[$el['font']][1].';font-size:'.$pt($el['size']),
                    '<div class="cert-sig-pic">'.(($src = $url($el['src'])) ? '<img src="'.e($src).'" alt="">' : '').'</div>'
                    .'<div class="cert-sig-line" style="border-top:'.$mm(0.35).' solid '.$el['line'].'"></div>'
                    .'<div class="cert-sig-name">'.e(self::fill($el['name'], $values)).'</div>'
                    .'<div class="cert-sig-role">'.e(self::fill($el['role'], $values)).'</div>'],
                'seal' => ['seal', '', CertificateArt::seal($el['style'])
                    .'<div class="cert-seal-tx" style="'.self::sealTextBox($el, $w, $h, $mm).';color:'.$el['color'].';font-family:'.self::FONTS[$el['font']][1].';font-size:'.$pt($el['size']).'">'.nl2br(e(self::fill($el['tx'], $values)), false).'</div>'],
                'shape' => ['shape', ';background:'.($el['fill'] === 'none' ? 'transparent' : $el['fill']).';opacity:'.$el['op']
                    .($el['stroke'] !== 'none' && $el['sw'] > 0 ? ';border:'.$mm($el['sw']).' solid '.$el['stroke'] : '')
                    .';border-radius:'.($el['shape'] === 'circle' ? '50%' : ($el['shape'] === 'pill' ? '9999px' : $mm($el['rad']))), ''],
                'line' => ['line', '', '<div style="position:absolute;left:0;right:0;top:50%;border-top:'.$mm($el['sw']).' '.$el['style'].' '.$el['color'].';transform:translateY(-50%)"></div>'],
                default => ['shape', '', ''],
            };
            $elements[] = ['style' => $box.$css, 'kind' => $kind, 'html' => $html];
        }

        return ['w' => $w, 'h' => $h, 'style' => $style, 'frame' => CertificateArt::frame((string) ($page['frame'] ?? 'none')), 'elements' => $elements];
    }

    /**
     * Where a seal's words sit: on the circle of its drawing, which keeps its shape in the middle of the element's box.
     *
     * @param  array<string, mixed>  $el
     */
    private static function sealTextBox(array $el, float $pageW, float $pageH, callable $mm): string
    {
        [$cx, $cy, $r] = CertificateArt::SEAL_TEXT[$el['style']] ?? [50, 50, 30];
        $boxW = $el['w'] * $pageW;
        $boxH = $el['h'] * $pageH;
        $side = min($boxW, $boxH);

        return 'left:'.$mm(($boxW - $side) / 2 + $side * ($cx - $r) / 100).';top:'.$mm(($boxH - $side) / 2 + $side * ($cy - $r) / 100)
            .';width:'.$mm($side * 2 * $r / 100).';height:'.$mm($side * 2 * $r / 100);
    }

    // ------------------------------------------------------------------
    // Templates
    // ------------------------------------------------------------------

    /**
     * The ready-made designs: key => [name, orientation, page]. Positions are fractions, so each one fits any paper.
     *
     * @return array<string, array{name: string, orientation: string, page: array<string, mixed>}>
     */
    public static function templates(): array
    {
        $t = fn (string $tx, float $y, float $h, float $size, array $more = []) => ['t' => 'text', 'tx' => $tx, 'x' => 0.1, 'y' => $y, 'w' => 0.8, 'h' => $h, 'size' => $size] + $more;
        $verify = fn (string $color, float $y = 0.925) => $t('Certificate {code} · Check it at {link}', $y, 0.03, 7, ['color' => $color, 'font' => 'jakarta']);
        $sig = fn (float $x, float $y, string $name, string $role, string $line, array $more = []) => ['t' => 'signature', 'x' => $x, 'y' => $y, 'w' => 0.24, 'h' => 0.15, 'name' => $name, 'role' => $role, 'line' => $line] + $more;
        $seal = fn (string $style, float $x, float $y, float $w, float $h, string $tx = '') => ['t' => 'seal', 'style' => $style, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'tx' => $tx];
        $logo = fn (float $y, float $h = 0.08) => ['t' => 'logo', 'x' => 0.42, 'y' => $y, 'w' => 0.16, 'h' => $h];

        return [
            'classic-gold' => ['name' => 'Classic gold', 'orientation' => 'landscape', 'page' => [
                'bg' => '#fffdf6', 'frame' => 'gold', 'c1' => '#1f2a44', 'c2' => '#c9a227', 'c3' => '#f6efd9', 'font' => 'lora',
                'elements' => [
                    $logo(0.085),
                    $t('Certificate', 0.17, 0.1, 40, ['font' => 'cinzel', 'color' => '#1f2a44', 'weight' => 700, 'upper' => true, 'ls' => 0.16]),
                    $t('of attendance', 0.27, 0.05, 13, ['font' => 'montserrat', 'color' => '#a8861a', 'weight' => 600, 'upper' => true, 'ls' => 0.35]),
                    $t('This is to certify that', 0.35, 0.05, 13, ['italic' => true, 'color' => '#4b5563']),
                    $t('{name}', 0.405, 0.13, 46, ['font' => 'greatvibes', 'color' => '#1f2a44']),
                    ['t' => 'line', 'x' => 0.25, 'y' => 0.535, 'w' => 0.5, 'h' => 0.01, 'color' => '#c9a227', 'sw' => 0.5],
                    $t('attended “{event}” on {date}, for {hours}.', 0.565, 0.09, 13, ['color' => '#374151']),
                    $sig(0.12, 0.69, '{host}', 'Host', '#1f2a44'),
                    $seal('rosette', 0.445, 0.67, 0.11, 0.2),
                    $sig(0.64, 0.69, '{date}', 'Date', '#1f2a44'),
                    $verify('#6b7280'),
                ],
            ]],
            'modern-navy' => ['name' => 'Modern navy', 'orientation' => 'landscape', 'page' => [
                'bg' => '#ffffff', 'frame' => 'band', 'c1' => '#0f2747', 'c2' => '#2fb6c9', 'c3' => '#e6f6f8', 'font' => 'montserrat',
                'elements' => [
                    ['t' => 'logo', 'x' => 0.03, 'y' => 0.07, 'w' => 0.12, 'h' => 0.1],
                    ['t' => 'text', 'tx' => 'Certificate', 'x' => 0.25, 'y' => 0.12, 'w' => 0.68, 'h' => 0.11, 'size' => 44, 'weight' => 800, 'color' => '#0f2747', 'align' => 'l', 'upper' => true, 'ls' => 0.04],
                    ['t' => 'text', 'tx' => 'of attendance', 'x' => 0.25, 'y' => 0.23, 'w' => 0.68, 'h' => 0.05, 'size' => 14, 'weight' => 600, 'color' => '#2fb6c9', 'align' => 'l', 'upper' => true, 'ls' => 0.3],
                    ['t' => 'text', 'tx' => 'Proudly given to', 'x' => 0.25, 'y' => 0.36, 'w' => 0.68, 'h' => 0.05, 'size' => 12, 'color' => '#6b7280', 'align' => 'l'],
                    ['t' => 'text', 'tx' => '{name}', 'x' => 0.25, 'y' => 0.41, 'w' => 0.68, 'h' => 0.11, 'size' => 36, 'weight' => 700, 'color' => '#0f2747', 'align' => 'l', 'font' => 'playfair'],
                    ['t' => 'shape', 'x' => 0.25, 'y' => 0.53, 'w' => 0.12, 'h' => 0.008, 'fill' => '#2fb6c9'],
                    ['t' => 'text', 'tx' => 'for attending {event} on {date} ({hours}).', 'x' => 0.25, 'y' => 0.57, 'w' => 0.66, 'h' => 0.09, 'size' => 12.5, 'color' => '#374151', 'align' => 'l'],
                    $sig(0.25, 0.71, '{host}', 'Host', '#0f2747', ['w' => 0.26]),
                    $seal('medal', 0.78, 0.6, 0.12, 0.25),
                    ['t' => 'text', 'tx' => 'Certificate {code} · {link}', 'x' => 0.25, 'y' => 0.925, 'w' => 0.5, 'h' => 0.03, 'size' => 7, 'color' => '#9ca3af', 'align' => 'l'],
                ],
            ]],
            'elegant-ribbon' => ['name' => 'Elegant ribbon', 'orientation' => 'landscape', 'page' => [
                'bg' => '#fffaf5', 'frame' => 'ribbon', 'c1' => '#7a1f3d', 'c2' => '#d9a441', 'c3' => '#f5e6d8', 'font' => 'cormorant',
                'elements' => [
                    $t('Certificate of Attendance', 0.14, 0.1, 34, ['font' => 'playfair', 'weight' => 700, 'color' => '#7a1f3d']),
                    $t('is presented to', 0.27, 0.05, 15, ['italic' => true, 'color' => '#6b4a3a']),
                    $t('{name}', 0.33, 0.14, 50, ['font' => 'alexbrush', 'color' => '#7a1f3d']),
                    ['t' => 'line', 'x' => 0.28, 'y' => 0.475, 'w' => 0.44, 'h' => 0.01, 'color' => '#d9a441', 'sw' => 0.6],
                    $t('for taking part in {event}, held on {date}.', 0.51, 0.09, 15, ['color' => '#3f2a20', 'weight' => 600]),
                    $seal('rosette', 0.445, 0.63, 0.11, 0.2),
                    $sig(0.14, 0.7, '{host}', 'Host', '#7a1f3d'),
                    $sig(0.62, 0.7, '{brand}', 'Organizer', '#7a1f3d'),
                    $verify('#8a7466', 0.92),
                ],
            ]],
            'minimal' => ['name' => 'Minimal', 'orientation' => 'landscape', 'page' => [
                'bg' => '#ffffff', 'frame' => 'line', 'c1' => '#111827', 'c2' => '#6e5bff', 'c3' => '#f3f4f6', 'font' => 'jakarta',
                'elements' => [
                    $logo(0.1, 0.07),
                    $t('Certificate of attendance', 0.22, 0.06, 13, ['weight' => 700, 'upper' => true, 'ls' => 0.3, 'color' => '#6e5bff']),
                    $t('{name}', 0.32, 0.13, 40, ['weight' => 800, 'color' => '#111827']),
                    $t('attended {event}', 0.47, 0.06, 15, ['color' => '#374151']),
                    $t('{date} · {hours}', 0.53, 0.05, 12, ['color' => '#6b7280']),
                    $sig(0.38, 0.68, '{host}', 'Host', '#111827'),
                    $verify('#9ca3af'),
                ],
            ]],
            'school-bright' => ['name' => 'School stars', 'orientation' => 'landscape', 'page' => [
                'bg' => '#fffbea', 'frame' => 'stars', 'c1' => '#2563eb', 'c2' => '#f59e0b', 'c3' => '#fde68a', 'font' => 'poppins',
                'elements' => [
                    $t('Certificate', 0.13, 0.12, 46, ['weight' => 800, 'color' => '#2563eb', 'font' => 'poppins']),
                    $t('of attendance', 0.25, 0.06, 16, ['weight' => 600, 'color' => '#f59e0b', 'upper' => true, 'ls' => 0.2]),
                    $t('Great job,', 0.34, 0.05, 14, ['color' => '#374151']),
                    $t('{name}!', 0.39, 0.13, 42, ['font' => 'dancing', 'weight' => 700, 'color' => '#db2777']),
                    $t('You joined {event} on {date}.', 0.54, 0.07, 15, ['color' => '#1f2937', 'weight' => 600]),
                    $seal('burst', 0.43, 0.63, 0.14, 0.24, 'Well done!'),
                    $sig(0.12, 0.7, '{host}', 'Teacher', '#2563eb'),
                    $sig(0.64, 0.7, '{date}', 'Date', '#2563eb'),
                    $verify('#92400e'),
                ],
            ]],
            'corporate-waves' => ['name' => 'Corporate waves', 'orientation' => 'landscape', 'page' => [
                'bg' => '#ffffff', 'frame' => 'waves', 'c1' => '#1e3a8a', 'c2' => '#38bdf8', 'c3' => '#e0f2fe', 'font' => 'montserrat',
                'elements' => [
                    $logo(0.19, 0.08),
                    $t('Certificate of Attendance', 0.29, 0.08, 30, ['weight' => 800, 'color' => '#1e3a8a']),
                    $t('This certifies that', 0.39, 0.05, 12, ['color' => '#6b7280']),
                    $t('{name}', 0.44, 0.11, 36, ['font' => 'playfair', 'weight' => 700, 'color' => '#0f172a']),
                    $t('attended {event} on {date} for {hours}.', 0.56, 0.07, 12.5, ['color' => '#334155']),
                    $sig(0.14, 0.66, '{host}', 'Host', '#1e3a8a'),
                    $seal('stamp', 0.445, 0.64, 0.11, 0.19, '{year}') + ['color' => '#1e3a8a', 'size' => 11],
                    $sig(0.62, 0.66, '{brand}', 'Organizer', '#1e3a8a'),
                    $verify('#64748b', 0.8),
                ],
            ]],
            'seminar-geometric' => ['name' => 'Seminar green', 'orientation' => 'landscape', 'page' => [
                'bg' => '#ffffff', 'frame' => 'geometric', 'c1' => '#065f46', 'c2' => '#34d399', 'c3' => '#a7f3d0', 'font' => 'poppins',
                'elements' => [
                    $logo(0.08, 0.08),
                    $t('Certificate', 0.18, 0.11, 42, ['weight' => 800, 'color' => '#065f46', 'upper' => true, 'ls' => 0.08]),
                    $t('of participation', 0.29, 0.05, 13, ['weight' => 600, 'color' => '#059669', 'upper' => true, 'ls' => 0.3]),
                    $t('{name}', 0.39, 0.12, 40, ['font' => 'greatvibes', 'color' => '#064e3b']),
                    $t('took part in the seminar “{event}” on {date}.', 0.53, 0.08, 13, ['color' => '#1f2937']),
                    $sig(0.16, 0.68, '{host}', 'Speaker', '#065f46'),
                    $sig(0.6, 0.68, '{brand}', 'Organizer', '#065f46'),
                    $verify('#6b7280'),
                ],
            ]],
            'banknote' => ['name' => 'Banknote', 'orientation' => 'landscape', 'page' => [
                'bg' => '#fbfaf3', 'frame' => 'guilloche', 'c1' => '#14532d', 'c2' => '#a16207', 'c3' => '#ecfccb', 'font' => 'merriweather',
                'elements' => [
                    $t('Certificate of Attendance', 0.17, 0.09, 30, ['font' => 'cinzel', 'weight' => 700, 'color' => '#14532d']),
                    $t('awarded to', 0.28, 0.05, 12, ['italic' => true, 'color' => '#57534e']),
                    $t('{name}', 0.34, 0.12, 38, ['font' => 'playfair', 'weight' => 700, 'color' => '#1c1917']),
                    $t('for attending {event} on {date}', 0.48, 0.07, 13, ['color' => '#44403c']),
                    $seal('laurel', 0.43, 0.57, 0.14, 0.23, '★'),
                    $sig(0.16, 0.65, '{host}', 'Host', '#14532d'),
                    $sig(0.6, 0.65, '{date}', 'Date', '#14532d'),
                    $verify('#57534e', 0.85),
                ],
            ]],
            'art-deco' => ['name' => 'Art deco', 'orientation' => 'landscape', 'page' => [
                'bg' => '#111827', 'frame' => 'deco', 'c1' => '#d4af37', 'c2' => '#f5e7b2', 'c3' => '#1f2937', 'font' => 'cinzel',
                'elements' => [
                    $t('Certificate', 0.16, 0.11, 44, ['font' => 'cinzel', 'weight' => 700, 'color' => '#d4af37', 'upper' => true, 'ls' => 0.2]),
                    $t('of attendance', 0.27, 0.05, 13, ['font' => 'montserrat', 'weight' => 600, 'color' => '#f5e7b2', 'upper' => true, 'ls' => 0.4]),
                    $t('{name}', 0.37, 0.13, 46, ['font' => 'greatvibes', 'color' => '#ffffff']),
                    ['t' => 'line', 'x' => 0.3, 'y' => 0.51, 'w' => 0.4, 'h' => 0.01, 'color' => '#d4af37', 'sw' => 0.5],
                    $t('{event} · {date}', 0.54, 0.06, 13, ['font' => 'montserrat', 'color' => '#e5e7eb']),
                    $sig(0.14, 0.68, '{host}', 'Host', '#d4af37', ['color' => '#f5e7b2']),
                    $seal('shield', 0.455, 0.66, 0.09, 0.19),
                    $sig(0.62, 0.68, '{date}', 'Date', '#d4af37', ['color' => '#f5e7b2']),
                    $verify('#9ca3af'),
                ],
            ]],
            'classic-portrait' => ['name' => 'Classic, upright', 'orientation' => 'portrait', 'page' => [
                'bg' => '#ffffff', 'frame' => 'classic', 'c1' => '#1f2a44', 'c2' => '#b68d2c', 'c3' => '#f3ecd8', 'font' => 'lora',
                'elements' => [
                    ['t' => 'logo', 'x' => 0.38, 'y' => 0.08, 'w' => 0.24, 'h' => 0.07],
                    $t('Certificate', 0.18, 0.07, 36, ['font' => 'cinzel', 'weight' => 700, 'color' => '#1f2a44', 'upper' => true, 'ls' => 0.12]),
                    $t('of attendance', 0.25, 0.035, 12, ['font' => 'montserrat', 'weight' => 600, 'color' => '#b68d2c', 'upper' => true, 'ls' => 0.35]),
                    $t('This is to certify that', 0.33, 0.035, 12, ['italic' => true, 'color' => '#4b5563']),
                    $t('{name}', 0.37, 0.09, 40, ['font' => 'greatvibes', 'color' => '#1f2a44']),
                    ['t' => 'line', 'x' => 0.2, 'y' => 0.465, 'w' => 0.6, 'h' => 0.008, 'color' => '#b68d2c', 'sw' => 0.5],
                    $t('attended “{event}” on {date}, for {hours}.', 0.49, 0.08, 12.5, ['color' => '#374151']),
                    $seal('rosette', 0.4, 0.6, 0.2, 0.14),
                    ['t' => 'signature', 'x' => 0.1, 'y' => 0.77, 'w' => 0.34, 'h' => 0.1, 'name' => '{host}', 'role' => 'Host', 'line' => '#1f2a44'],
                    ['t' => 'signature', 'x' => 0.56, 'y' => 0.77, 'w' => 0.34, 'h' => 0.1, 'name' => '{date}', 'role' => 'Date', 'line' => '#1f2a44'],
                    $verify('#6b7280', 0.935),
                ],
            ]],
            'training-badge' => ['name' => 'Training badge', 'orientation' => 'landscape', 'page' => [
                'bg' => '#f8fafc', 'frame' => 'double', 'c1' => '#334155', 'c2' => '#f97316', 'c3' => '#fed7aa', 'font' => 'oswald',
                'elements' => [
                    $seal('medal', 0.1, 0.18, 0.16, 0.38, ''),
                    ['t' => 'text', 'tx' => 'Certificate of completion', 'x' => 0.31, 'y' => 0.17, 'w' => 0.6, 'h' => 0.08, 'size' => 28, 'weight' => 600, 'color' => '#334155', 'align' => 'l', 'upper' => true, 'font' => 'oswald'],
                    ['t' => 'text', 'tx' => '{name}', 'x' => 0.31, 'y' => 0.3, 'w' => 0.6, 'h' => 0.12, 'size' => 40, 'weight' => 700, 'color' => '#0f172a', 'align' => 'l', 'font' => 'montserrat'],
                    ['t' => 'shape', 'x' => 0.31, 'y' => 0.43, 'w' => 0.1, 'h' => 0.01, 'fill' => '#f97316'],
                    ['t' => 'text', 'tx' => 'completed the training “{event}” on {date} ({hours}).', 'x' => 0.31, 'y' => 0.47, 'w' => 0.58, 'h' => 0.1, 'size' => 13, 'color' => '#475569', 'align' => 'l', 'font' => 'montserrat'],
                    $sig(0.31, 0.66, '{host}', 'Trainer', '#334155', ['font' => 'montserrat']),
                    $sig(0.62, 0.66, '{brand}', 'Organizer', '#334155', ['font' => 'montserrat']),
                    ['t' => 'text', 'tx' => 'Certificate {code} · Check it at {link}', 'x' => 0.31, 'y' => 0.88, 'w' => 0.6, 'h' => 0.03, 'size' => 7, 'color' => '#94a3b8', 'align' => 'l', 'font' => 'jakarta'],
                ],
            ]],
            'blank' => ['name' => 'Blank page', 'orientation' => 'landscape', 'page' => [
                'bg' => '#ffffff', 'frame' => 'none', 'c1' => '#111827', 'c2' => '#6e5bff', 'c3' => '#f3f4f6', 'font' => 'jakarta',
                'elements' => [
                    $t('{name}', 0.42, 0.12, 36, ['weight' => 700]),
                ],
            ]],
        ];
    }

    /**
     * A template on a paper: its page, with the text sizes scaled to the paper (they are made for A4).
     *
     * @return array<string, mixed>
     */
    public static function fromTemplate(string $key, float $w, float $h): array
    {
        $page = (self::templates()[$key] ?? self::templates()['classic-gold'])['page'];
        $scale = min($w, $h) / 210;
        foreach ($page['elements'] as &$el) {
            if (isset($el['size']) || in_array($el['t'], ['text', 'signature', 'seal'], true)) {
                $el['size'] = round(($el['size'] ?? ($el['t'] === 'signature' ? 11 : ($el['t'] === 'seal' ? 8 : 14))) * $scale, 1);
            }
        }
        unset($el);

        return $page;
    }

    // ------------------------------------------------------------------
    // A meeting's certificates
    // ------------------------------------------------------------------

    /**
     * Who gets one in this room: on, which design, the rule, e-mail them, and since when it is on.
     *
     * @return array{on: bool, designId: ?int, rule: string, minutes: int, percent: int, email: bool, since: ?string}
     */
    public static function settings(MeetRoom $room): array
    {
        $saved = (array) $room->certificates;

        return [
            'on' => (bool) ($saved['on'] ?? false),
            'designId' => isset($saved['designId']) ? (int) $saved['designId'] : null,
            'rule' => self::pick($saved['rule'] ?? null, self::RULES, 'minutes'),
            'minutes' => max(1, min(720, (int) ($saved['minutes'] ?? 30))),
            'percent' => max(1, min(100, (int) ($saved['percent'] ?? 75))),
            'email' => (bool) ($saved['email'] ?? true),
            'since' => is_string($saved['since'] ?? null) ? $saved['since'] : null,
        ];
    }

    /** The room's design, while it is the owner's and not deleted. */
    public static function designFor(MeetRoom $room, ?int $designId = null): ?CertificateDesign
    {
        $designId ??= self::settings($room)['designId'];

        return $designId ? CertificateDesign::where('user_id', $room->usersId)->find($designId) : null;
    }

    /**
     * "At least 30 minutes", "At least 75% of the time it ran".
     *
     * @param  array{rule: string, minutes: int, percent: int}  $settings
     */
    public static function ruleLabel(array $settings): string
    {
        return $settings['rule'] === 'percent'
            ? 'At least '.$settings['percent'].'% of the time it ran'
            : 'At least '.self::duration($settings['minutes']);
    }

    /**
     * Gives certificates for one ended session, to every guest who stayed long enough (as the room's settings say),
     * once each. Marks the session done.
     *
     * @return array{given: int, emailed: int, design: bool}
     */
    public static function forSession(MeetRoom $room, MeetSession $session): array
    {
        $settings = self::settings($room);
        $design = self::designFor($room);
        if (! $design || ! $session->endedAt) {
            return ['given' => 0, 'emailed' => 0, 'design' => (bool) $design];
        }
        $ran = max(60, (int) $session->startedAt->diffInSeconds($session->endedAt, true));
        $needed = $settings['rule'] === 'percent' ? (int) ceil($ran * $settings['percent'] / 100) : $settings['minutes'] * 60;
        $heldOn = self::dayOf($session);

        $people = [];
        MeetParticipant::where('sessionId', $session->id)->where('roomId', $room->id)->where('role', 'guest')
            ->with('registration')->orderBy('id')->get()
            ->each(function (MeetParticipant $p) use (&$people) {
                $name = trim((string) ($p->registration?->name ?: $p->name));
                if ($name === '') {
                    return;
                }
                $key = $p->registrationId ? 'r:'.$p->registrationId : ($p->usersId ? 'u:'.$p->usersId : 'n:'.mb_substr(mb_strtolower($name), 0, 120));
                $people[$key] ??= ['name' => $name, 'email' => null, 'registrationId' => $p->registrationId, 'usersId' => $p->usersId, 'seconds' => 0];
                $people[$key]['seconds'] += (int) $p->seconds;
                $people[$key]['email'] ??= $p->registration?->email;
            });

        $given = $emailed = 0;
        foreach ($people as $key => $person) {
            if ($person['seconds'] < $needed) {
                continue;
            }
            $email = $person['email'] ?: ($person['usersId'] ? User::whereKey($person['usersId'])->value('email') : null);
            $certificate = self::give($room, $design, [
                'person_key' => $key,
                'name' => $person['name'],
                'email' => $email,
                'registration_id' => $person['registrationId'],
                'session_id' => $session->id,
                'minutes' => intdiv($person['seconds'], 60),
            ], $heldOn);
            if ($certificate) {
                $given++;
                if ($settings['email'] && self::send($certificate)) {
                    $emailed++;
                }
            }
        }
        $session->forceFill(['certificatesAt' => now()])->save();

        return ['given' => $given, 'emailed' => $emailed, 'design' => true];
    }

    /**
     * One certificate for one person (null when they already have one for this meeting on that day).
     *
     * @param  array{person_key: string, name: string, email: ?string, registration_id?: ?int, session_id?: ?int, minutes: int}  $person
     */
    public static function give(MeetRoom $room, CertificateDesign $design, array $person, CarbonInterface $heldOn): ?Certificate
    {
        $day = $heldOn->copy()->timezone(MeetTime::HOME)->format('Y-m-d');
        if (Certificate::where('room_id', $room->id)->whereDate('held_on', $day)->where('person_key', $person['person_key'])->exists()) {
            return null;
        }
        $owner = MeetRooms::owner($room);
        try {
            return Certificate::create([
                'user_id' => $room->usersId,
                'design_id' => $design->id,
                'room_id' => $room->id,
                'session_id' => $person['session_id'] ?? null,
                'registration_id' => $person['registration_id'] ?? null,
                'person_key' => $person['person_key'],
                'name' => mb_substr($person['name'], 0, 120),
                'email' => $person['email'] ? mb_substr($person['email'], 0, 190) : null,
                'event' => mb_substr((string) $room->title, 0, 150),
                'held_on' => $day,
                'minutes' => max(0, (int) $person['minutes']),
                'code' => self::newCode(),
                'snapshot' => $design->page() + ['logo' => $owner?->brandSettings()['logoPath'] ?? null],
            ]);
        } catch (QueryException) {
            return null; // given at the same moment by another run
        }
    }

    /** E-mails the certificate's link to its person, when there is an address. */
    public static function send(Certificate $certificate): bool
    {
        if (! $certificate->email || $certificate->isRevoked()) {
            return false;
        }
        try {
            Mail::to($certificate->email, $certificate->name)->send(new CertificateMail($certificate));
            $certificate->forceFill(['emailed_at' => now()])->save();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** A new unguessable code, as people read it: "K7QM-2XPB-9HTD". */
    public static function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $raw = '';
            for ($i = 0; $i < 12; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = implode('-', str_split($raw, 4));
        } while (Certificate::where('code', $code)->exists());

        return $code;
    }

    /** A code as someone typed it ("k7qm 2xpb 9htd") the way it is stored, or null. */
    public static function normalizeCode(string $code): ?string
    {
        $raw = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($raw) === 12 ? implode('-', str_split($raw, 4)) : null;
    }

    /** The day a session belongs to, Philippine time. */
    public static function dayOf(MeetSession $session): Carbon
    {
        return $session->startedAt->copy()->timezone(MeetTime::HOME)->startOfDay();
    }
}

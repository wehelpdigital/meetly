<?php

namespace App\Support;

/**
 * The little text format hosts write their e-mails in, turned into safe HTML
 * (and plain text) with merge fields filled in. Nothing the host or a guest
 * types can add HTML or scripts: everything is escaped first, and only these
 * marks become formatting:
 *
 *   **bold**   _italic_   [link text](https://…)   [[Button text]](https://…) (on a line of its own)
 *   # Big heading   ## Small heading   - a list item   a blank line starts a new paragraph
 *
 * Merge fields are {first_name}, {answer:company}...: their values are filled
 * in after the formatting, as plain text, so a guest's name can never become
 * a link or bold. A field nobody knows becomes empty. A link only works with
 * an http(s) or mailto: address (merge fields allowed: [Join]({join_link})).
 */
final class EmailMarkup
{
    /** A merge field: {name} or {answer:fieldid}. */
    public const FIELD = '/\{([a-z_]+(?::[a-z0-9]+)?)\}/';

    private const LINK = '/\[\[([^\]\n]+)\]\]\(\s*([^)\s]+)\s*\)|\[([^\]\n]+)\]\(\s*([^)\s]+)\s*\)/u';

    private const BUTTON_LINE = '/^\[\[([^\]\n]+)\]\]\(\s*([^)\s]+)\s*\)$/u';

    /**
     * A one-line text (a subject) with its merge fields filled in.
     *
     * @param  array<string, string>  $values
     */
    public static function line(string $template, array $values, int $max = 200): string
    {
        $text = self::fill(self::clean($template), $values, fn (string $value) => $value);

        return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $max));
    }

    /**
     * The e-mail body as HTML: one block per line (<h1>, <p>, <ul>, a button table), blank lines between,
     * so a Markdown mail template passes each through untouched.
     *
     * @param  array<string, string>  $values
     */
    public static function html(string $markup, array $values): string
    {
        $blocks = [];
        foreach (self::blocks($markup) as [$kind, $content]) {
            $blocks[] = match ($kind) {
                'h1', 'h2' => '<'.$kind.'>'.self::inlineHtml($content, $values).'</'.$kind.'>',
                'button' => self::buttonHtml($content[0], $content[1], $values),
                'list' => '<ul>'.implode('', array_map(fn (string $item) => '<li>'.self::inlineHtml($item, $values).'</li>', $content)).'</ul>',
                default => '<p>'.implode('<br>', array_map(fn (string $line) => self::inlineHtml($line, $values), $content)).'</p>',
            };
        }

        return implode("\n\n", $blocks);
    }

    /**
     * The same body as plain text (the e-mail's text part): links as "text (address)".
     *
     * @param  array<string, string>  $values
     */
    public static function text(string $markup, array $values): string
    {
        $blocks = [];
        foreach (self::blocks($markup) as [$kind, $content]) {
            $blocks[] = match ($kind) {
                'h1', 'h2' => self::inlineText($content, $values),
                'button' => self::inlineText($content[0], $values).((($url = self::url($content[1], $values)) !== null) ? ': '.$url : ''),
                'list' => implode("\n", array_map(fn (string $item) => '- '.self::inlineText($item, $values), $content)),
                default => implode("\n", array_map(fn (string $line) => self::inlineText($line, $values), $content)),
            };
        }

        return implode("\n\n", $blocks);
    }

    /**
     * The merge fields a text uses, e.g. ['first_name', 'answer:company'].
     *
     * @return list<string>
     */
    public static function fieldsIn(string $text): array
    {
        preg_match_all(self::FIELD, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    // ------------------------------------------------------------------

    /**
     * The body's blocks: [kind, content]. Paragraphs are lists of lines; a list is its items; a button is [text, url].
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private static function blocks(string $markup): array
    {
        $blocks = [];
        $paragraph = [];
        $list = [];
        $flush = function () use (&$blocks, &$paragraph, &$list) {
            if ($paragraph !== []) {
                $blocks[] = ['p', $paragraph];
                $paragraph = [];
            }
            if ($list !== []) {
                $blocks[] = ['list', $list];
                $list = [];
            }
        };

        foreach (explode("\n", self::clean($markup)) as $line) {
            $line = trim($line);
            if ($line === '') {
                $flush();
            } elseif (preg_match('/^(#{1,2})\s+(.+)$/u', $line, $m)) {
                $flush();
                $blocks[] = [strlen($m[1]) === 1 ? 'h1' : 'h2', $m[2]];
            } elseif (preg_match(self::BUTTON_LINE, $line, $m)) {
                $flush();
                $blocks[] = ['button', [trim($m[1]), $m[2]]];
            } elseif (preg_match('/^[-*•]\s+(.+)$/u', $line, $m)) {
                if ($paragraph !== []) {
                    $blocks[] = ['p', $paragraph];
                    $paragraph = [];
                }
                $list[] = $m[1];
            } else {
                if ($list !== []) {
                    $blocks[] = ['list', $list];
                    $list = [];
                }
                $paragraph[] = $line;
            }
        }
        $flush();

        return $blocks;
    }

    /** @param  array<string, string>  $values */
    private static function inlineHtml(string $text, array $values): string
    {
        $links = [];
        $text = (string) preg_replace_callback(self::LINK, function (array $m) use (&$links, $values) {
            $isButton = ($m[1] ?? '') !== '';
            $label = $isButton ? $m[1] : $m[3];
            $url = self::url($isButton ? $m[2] : $m[4], $values);
            $labelHtml = self::formatHtml($label, $values);
            $links[] = $url !== null ? '<a href="'.e($url).'" target="_blank" rel="noopener">'.$labelHtml.'</a>' : $labelHtml;

            return "\u{E000}".(count($links) - 1)."\u{E001}";
        }, $text);

        return (string) preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', fn (array $m) => $links[(int) $m[1]] ?? '', self::formatHtml($text, $values));
    }

    /**
     * Escapes, then bold and italic, then the merge fields as escaped text.
     *
     * @param  array<string, string>  $values
     */
    private static function formatHtml(string $text, array $values): string
    {
        $fields = [];
        $text = (string) preg_replace_callback(self::FIELD, function (array $m) use (&$fields) {
            $fields[] = $m[1];

            return "\u{E002}".(count($fields) - 1)."\u{E003}";
        }, $text);
        $html = e($text);
        $html = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $html);
        $html = (string) preg_replace('/(?<![\p{L}\p{N}_])_(?=\S)(.+?)(?<=\S)_(?![\p{L}\p{N}_])/u', '<em>$1</em>', $html);

        return (string) preg_replace_callback('/\x{E002}(\d+)\x{E003}/u', function (array $m) use ($fields, $values) {
            $value = (string) ($values[$fields[(int) $m[1]] ?? ''] ?? '');

            return str_replace(["\r\n", "\n"], '<br>', e($value));
        }, $html);
    }

    /** @param  array<string, string>  $values */
    private static function inlineText(string $text, array $values): string
    {
        $text = (string) preg_replace_callback(self::LINK, function (array $m) use ($values) {
            $isButton = ($m[1] ?? '') !== '';
            $label = self::formatText($isButton ? $m[1] : $m[3], $values);
            $url = self::url($isButton ? $m[2] : $m[4], $values);

            return $url !== null && $url !== $label ? $label.' ('.$url.')' : $label;
        }, $text);

        return self::formatText($text, $values);
    }

    /** @param  array<string, string>  $values */
    private static function formatText(string $text, array $values): string
    {
        $fields = [];
        $text = (string) preg_replace_callback(self::FIELD, function (array $m) use (&$fields) {
            $fields[] = $m[1];

            return "\u{E002}".(count($fields) - 1)."\u{E003}";
        }, $text);
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])_(?=\S)(.+?)(?<=\S)_(?![\p{L}\p{N}_])/u', '$1', $text);

        return (string) preg_replace_callback('/\x{E002}(\d+)\x{E003}/u', fn (array $m) => (string) ($values[$fields[(int) $m[1]] ?? ''] ?? ''), $text);
    }

    /** @param  array<string, string>  $values */
    private static function buttonHtml(string $label, string $url, array $values): string
    {
        $href = self::url($url, $values);
        if ($href === null) {
            return '<p>'.self::formatHtml($label, $values).'</p>';
        }

        return '<table class="action" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr><td align="center">'
            .'<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"><tr><td align="center">'
            .'<table border="0" cellpadding="0" cellspacing="0" role="presentation"><tr><td>'
            .'<a href="'.e($href).'" class="button button-primary" target="_blank" rel="noopener">'.self::formatHtml($label, $values).'</a>'
            .'</td></tr></table></td></tr></table></td></tr></table>';
    }

    /**
     * A link's address with its merge fields filled in, when it is a real web or mailto: address.
     *
     * @param  array<string, string>  $values
     */
    private static function url(string $raw, array $values): ?string
    {
        $raw = html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/^'.trim(self::FIELD, '/').'$/', $raw, $m)) {
            $url = trim((string) ($values[$m[1]] ?? ''));
        } elseif (stripos($raw, 'mailto:') === 0) {
            $url = self::fill($raw, $values, fn (string $value) => (string) preg_replace('/[\s<>"]/', '', $value));
        } else {
            $url = self::fill($raw, $values, fn (string $value) => rawurlencode($value));
        }
        if (preg_match('/^mailto:[^\s<>"]+@[^\s<>"]+$/i', $url)) {
            return mb_substr($url, 0, 500);
        }

        return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? mb_substr($url, 0, 2000) : null;
    }

    /**
     * Fills the merge fields of $text, each value passed through $escape.
     *
     * @param  array<string, string>  $values
     * @param  callable(string): string  $escape
     */
    private static function fill(string $text, array $values, callable $escape): string
    {
        return (string) preg_replace_callback(self::FIELD, fn (array $m) => $escape((string) ($values[$m[1]] ?? '')), $text);
    }

    /** Line breaks made plain, control and private-use characters (our placeholders) removed. */
    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{E000}-\x{E003}]/u', '', $text);
    }
}

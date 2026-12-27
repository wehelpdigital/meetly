<?php

namespace App\Services\Meet;

use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Usage\UsageMeter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Presentations for the meeting stage (public/meet-app/js/meet-slides.js):
 * every deck is a PDF in the owner's library (MeetMedia kind "document"),
 * drawn page by page in each browser with PDF.js. PowerPoint and Keynote
 * decks come in as a PDF export (uploaded through media.upload.*); a Google
 * Slides deck is fetched here from its link:
 *
 *   https://docs.google.com/presentation/d/{id}/export/pdf
 *
 * which works when the deck is shared "Anyone with the link". A private deck
 * answers with Google's sign-in page instead of a PDF; that is told apart from
 * a deck that does not exist. The PDF must fit MAX_BYTES and the owner's
 * storage (UsageMeter). Errors are RuntimeExceptions written for people
 * (App\Support\SafeErrors), with the HTTP status to answer as their code.
 */
final class MeetSlides
{
    /** The biggest deck (an upload or an import), in bytes. */
    public const MAX_BYTES = 100 * 1024 * 1024;

    /** Where Google Slides hands out a deck as a PDF. */
    public const EXPORT_URL = 'https://docs.google.com/presentation/d/%s/export/pdf';

    /** Seconds Google may take to make the PDF of a big deck. */
    private const TIMEOUT = 90;

    public function __construct(private UsageMeter $usage) {}

    /**
     * The presentation's id in a Google Slides link (…/presentation/d/{id}/edit, /u/0/d/{id}, ?id=…),
     * or null when it is not one. A "Publish to the web" link (/d/e/…) has no exportable id.
     */
    public static function presentationId(string $link): ?string
    {
        $link = trim($link);
        if (preg_match('~^[A-Za-z0-9_-]{25,100}$~', $link)) {
            return $link;
        }
        $parts = parse_url(str_contains($link, '://') ? $link : 'https://'.$link);
        if (! is_array($parts) || strtolower((string) ($parts['host'] ?? '')) !== 'docs.google.com') {
            return null;
        }
        $path = (string) ($parts['path'] ?? '');
        if (preg_match('~^/presentation(?:/u/\d+)?/d/(?!e/)([A-Za-z0-9_-]{25,100})(?:/|$)~', $path, $m)) {
            return $m[1];
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $id = $query['id'] ?? null;
        if (str_starts_with($path, '/presentation') && is_string($id) && preg_match('~^[A-Za-z0-9_-]{25,100}$~', $id)) {
            return $id;
        }

        return null;
    }

    /** Fetches a Google Slides deck as a PDF into the user's library. */
    public function importGoogle(User $user, string $link): MeetMedia
    {
        $id = self::presentationId($link);
        if ($id === null) {
            throw new RuntimeException('That isn’t a Google Slides link. Open the deck in Google Slides and copy the address from the browser (it has docs.google.com/presentation/d/ in it).', 422);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'deck');
        if ($tmp === false) {
            throw new RuntimeException('The deck could not be fetched right now. Try again in a moment.', 500);
        }
        try {
            [$bytes, $name] = $this->download(sprintf(self::EXPORT_URL, $id), $tmp);
            if (! $this->usage->canStore($user, $bytes)) {
                throw new RuntimeException('Your library is full ('.MediaStorage::humanBytes($this->usage->storageCapBytes($user)).' on the '.$user->currentPlan()['name'].' plan). Delete old recordings or files, or add storage, to import this deck.', 413);
            }
            $path = MediaStorage::newPath((int) $user->id, 'pdf');
            MediaStorage::putLocalFile($path, $tmp, 'application/pdf');
        } finally {
            @unlink($tmp);
        }

        return MeetMedia::create([
            'usersId' => $user->id,
            'kind' => 'document',
            'source' => 'google',
            'name' => $name,
            'path' => $path,
            'mime' => 'application/pdf',
            'sizeBytes' => $bytes,
            'status' => 'ready',
            'meta' => ['googleId' => $id, 'originalName' => $name],
            'delete_status' => 'active',
        ]);
    }

    /**
     * The export into $file, checked on the way: a PDF, at most MAX_BYTES.
     *
     * @return array{0: int, 1: string} [bytes, file name]
     */
    private function download(string $url, string $file): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT)->connectTimeout(10)
                ->withHeaders(['Accept' => 'application/pdf'])
                ->withOptions(['stream' => true, 'read_timeout' => 30, 'allow_redirects' => ['max' => 5]])
                ->get($url);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Google Slides did not answer. Try again in a moment.', 502);
        }

        $status = $response->status();
        if ($status === 404) {
            throw new RuntimeException('We couldn’t find that presentation. Check the link (the deck may have been deleted).', 404);
        }
        if ($status === 401 || $status === 403) {
            throw new RuntimeException(self::privateMessage(), 403);
        }
        if ($status === 429 || $status >= 500) {
            throw new RuntimeException('Google Slides is busy right now. Try again in a minute.', 502);
        }
        if (! $response->successful()) {
            throw new RuntimeException('Google Slides answered '.$status.' instead of the deck. Try again in a moment.', 502);
        }
        $declared = (int) $response->header('Content-Length');
        if ($declared > self::MAX_BYTES) {
            throw new RuntimeException(self::tooBigMessage(), 413);
        }

        $body = $response->toPsrResponse()->getBody();
        $out = fopen($file, 'wb');
        if ($out === false) {
            throw new RuntimeException('The deck could not be fetched right now. Try again in a moment.', 500);
        }
        $bytes = 0;
        $head = '';
        $idle = 0;
        $broken = false;
        try {
            while (! $body->eof() && $bytes <= self::MAX_BYTES) {
                $piece = $body->read(1024 * 1024);
                if ($piece === '') {
                    if (++$idle > 3) {
                        $broken = true;
                        break;
                    }

                    continue;
                }
                $idle = 0;
                if (strlen($head) < 8) {
                    $head .= substr($piece, 0, 8 - strlen($head));
                }
                $bytes += strlen($piece);
                if ($bytes <= self::MAX_BYTES) {
                    fwrite($out, $piece);
                }
            }
        } catch (Throwable $e) {
            $broken = true;
        } finally {
            fclose($out);
            $body->close();
        }
        if ($bytes > self::MAX_BYTES) {
            throw new RuntimeException(self::tooBigMessage(), 413);
        }
        if ($broken) {
            throw new RuntimeException('The download from Google Slides broke off. Try again in a moment.', 502);
        }

        // a deck that isn't shared: Google answers with its sign-in page (HTML), not a PDF
        if (! str_starts_with($head, '%PDF-')) {
            throw new RuntimeException(self::privateMessage(), 403);
        }

        return [$bytes, self::fileName((string) $response->header('Content-Disposition'))];
    }

    private static function privateMessage(): string
    {
        return 'This deck is private, so LemonJuice can’t open it. In Google Slides choose Share › General access › “Anyone with the link” (Viewer), then paste the link again. Or download it as a PDF (File › Download › PDF) and upload that.';
    }

    private static function tooBigMessage(): string
    {
        return 'That deck is too big: a presentation can be at most '.MediaStorage::humanBytes(self::MAX_BYTES).'. Try smaller pictures in it, or split it in two.';
    }

    /** The deck's title from Google's Content-Disposition (filename* first), as "Title.pdf". */
    private static function fileName(string $disposition): string
    {
        $name = '';
        if (preg_match("~filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;]+)~", $disposition, $m)) {
            $name = rawurldecode(trim($m[1], " \"'"));
        } elseif (preg_match('~filename\s*=\s*"?([^";]+)"?~', $disposition, $m)) {
            $name = trim($m[1]);
        }
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"<>|*?:\\\\\/]/u', '', $name));
        $name = (string) preg_replace('/\.pdf$/i', '', $name);
        if ($name === '') {
            $name = 'Google Slides deck';
        }

        return Str::limit($name, 180, '').'.pdf';
    }
}

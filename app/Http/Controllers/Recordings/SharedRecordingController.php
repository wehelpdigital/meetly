<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetEdit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The share page of a recording (port of DS AXIS's public episode page; no
 * login): /r/{token} while its owner has sharing on (`?embed=1`: just the
 * player, for an iframe), and the video itself (/r/{token}/video: a 302 to a
 * fresh signed link; `?part=thumb` the poster). Anything not shared, deleted
 * or unknown is a 404.
 *
 * Search engines are kept out (X-Robots-Tag and the robots meta say noindex)
 * unless the owner switched "Show in search engines" on (isIndexable). The
 * page carries Open Graph / Twitter tags (title, summary, poster) so a shared
 * link previews well in chats.
 *
 * When the owner made an edited copy and chose it for the share page
 * (episodeUsesEdit), the page plays the copy, and its chapter, transcript and
 * quote times are moved through its pieces (App\Services\Meet\MeetEdit).
 */
class SharedRecordingController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $rec = self::sharedRecording($token);
        if (! $rec) {
            return response()->view('recordings.shared', ['missing' => true], 404)->header('X-Robots-Tag', 'noindex');
        }
        $notes = $rec->json('notes') ?: [];
        $transcript = $rec->transcriptLines();
        $copy = self::editedCopy($rec);
        if ($copy) {
            $pieces = MeetEdit::piecesOf($rec, $copy);
            $notes = MeetEdit::mapNotes($notes, $pieces);
            $transcript = MeetEdit::mapTranscript($transcript, $pieces);
        }
        $media = $copy ?: $rec->media;
        $indexable = (bool) $rec->isIndexable;
        $owner = $rec->owner;

        return response()->view('recordings.shared', [
            'missing' => false,
            'embed' => $request->boolean('embed'),
            'rec' => $rec,
            'host' => $owner ? $owner->name : null,
            'meeting' => $rec->room && $rec->room->delete_status === 'active' ? $rec->room->title : null,
            'notes' => $notes,
            'about' => self::about($notes),
            'transcript' => $transcript,
            'videoUrl' => route('recordings.public.media', ['token' => $token]),
            'posterUrl' => $media->thumbPath ? route('recordings.public.media', ['token' => $token, 'part' => 'thumb']) : null,
            'lengthSec' => $media->durationMs > 0 ? $media->durationMs / 1000 : $rec->durationMs / 1000,
            'width' => $media->width ?: $rec->width,
            'height' => $media->height ?: $rec->height,
            'pageUrl' => route('recordings.public', ['token' => $token]),
            'date' => self::date($rec),
            'indexable' => $indexable,
        ])->header('X-Robots-Tag', $indexable ? 'index, follow' : 'noindex, nofollow');
    }

    public function media(Request $request, string $token): BaseResponse|RedirectResponse
    {
        $rec = self::sharedRecording($token);
        abort_unless($rec, 404);
        $media = self::editedCopy($rec) ?: $rec->media;

        if ($request->query('part') === 'thumb') {
            abort_unless($media->thumbPath, 404);
            $response = MediaStorage::serve($request, $media->thumbPath, 'image/jpeg', null, 'public, max-age=3600');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        }

        $go = redirect()->away($media->publicUrl(6), 302);
        $go->headers->set('Cache-Control', 'no-store');

        return $go;
    }

    // ------------------------------------------------------------------

    /** A shared, ready recording with its video, by token; else null. */
    public static function sharedRecording(mixed $token): ?MeetRecording
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{16,40}$/', $token)) {
            return null;
        }
        $rec = MeetRecording::active()->where('publicToken', $token)->where('isPublic', true)->with(['media', 'room', 'owner'])->first();
        if (! $rec || ! $rec->media || $rec->media->delete_status !== 'active' || $rec->media->status !== 'ready' || ! $rec->media->path) {
            return null;
        }

        return $rec;
    }

    /** The edited copy the owner chose for the share page (a ready video in their library), else null. */
    public static function editedCopy(MeetRecording $rec): ?MeetMedia
    {
        if (! $rec->episodeUsesEdit || ! $rec->editedMediaId) {
            return null;
        }
        $copy = MeetMedia::active()->forUser($rec->usersId)->where('id', $rec->editedMediaId)->where('status', 'ready')->first();

        return $copy && $copy->path && $copy->kind === 'video' ? $copy : null;
    }

    /** The description without its chapter lines (the page lists the chapters itself). */
    private static function about(array $notes): string
    {
        $text = (string) ($notes['description'] ?? ($notes['summary'] ?? ''));
        $text = preg_replace('/^\s*Chapters\s*$/mi', '', $text);
        $text = preg_replace('/^\s*\d{1,2}:\d{2}(?::\d{2})?\s+.*$/m', '', (string) $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $text));
    }

    private static function date(MeetRecording $rec): string
    {
        $at = $rec->startedAt();

        return $at ? $at->format('F j, Y') : '';
    }

    /** "20 sec", "42 min", "1 h 5 min" (minutes to the nearest one). */
    public static function length(float $sec): string
    {
        $sec = (int) round($sec);
        if ($sec < 60) {
            return max(1, $sec).' sec';
        }
        $minutes = (int) round($sec / 60);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h > 0 ? $h.' h '.$m.' min' : $m.' min';
    }
}

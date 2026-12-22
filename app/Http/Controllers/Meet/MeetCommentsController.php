<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Services\Streaming\LiveComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The comments under a meeting's live video on Facebook and YouTube, for the
 * room's owner (App\Services\Streaming\LiveComments):
 *
 *   index   GET /meet/comments/{code}?after={id}   new comments (reading the platforms when it is their
 *                                                   turn), how many watch there, what can't be read
 *   window  GET /meet/comments/{code}/window       the same in a window of its own (a second screen):
 *                                                   big, easy to read; "Show on screen" goes back to
 *                                                   the meeting's tab in the same browser
 */
class MeetCommentsController extends Controller
{
    use JsonEnvelope;

    public function index(Request $request, string $code, LiveComments $comments): JsonResponse
    {
        $room = $this->room($request, $code);
        if (! $room) {
            return $this->fail('That meeting was not found among yours.', 404);
        }
        $stream = LiveComments::streamOf($room);
        if ($stream) {
            $comments->refresh($stream);
        }

        return $this->ok($comments->forRoom($room, max(0, (int) $request->query('after'))));
    }

    public function window(Request $request, string $code): Response
    {
        $room = $this->room($request, $code);
        abort_unless($room !== null, 404);

        return response()->view('meet.comments-window', ['room' => $room])
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function room(Request $request, string $code): ?MeetRoom
    {
        return MeetRoom::active()->forUser($request->user()->id)->where('code', $code)->first();
    }
}

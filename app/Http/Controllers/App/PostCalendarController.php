<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Streaming\LivesAhead;
use App\Services\Streaming\SocialPosts;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Throwable;

/**
 * The post calendar (/posts), on every plan: what Meetly posted or scheduled
 * on the account's Facebook Pages and YouTube channels (SocialPosts): videos
 * from the video editor and live videos made ahead for meetings, on a month
 * calendar and in a list.
 *
 *   index    the page; it asks for refresh once it is open
 *   refresh  POST: the platforms asked how the open posts are doing (at most once a minute) → the posts
 *   update   PUT {publishAt}: a scheduled video moved to another time
 *   destroy  DELETE: a scheduled video taken back (Facebook: removed from the Page; YouTube: it stays private)
 */
class PostCalendarController extends Controller
{
    use JsonEnvelope;

    public function __construct(private SocialPosts $posts) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('app.posts', [
            'posts' => $this->rows($user),
            'connected' => count(LivesAhead::places($user)) > 0,
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        try {
            $checked = $this->posts->refresh($user);
        } catch (Throwable $e) {
            report($e);
            $checked = 0;
        }

        return $this->ok(['checked' => $checked, 'posts' => $this->rows($user)]);
    }

    public function update(Request $request, int $post): JsonResponse
    {
        $row = $this->own($request, $post);
        $v = Validator::make($request->all(), ['publishAt' => 'required|string|max:40'], ['publishAt.required' => 'Pick the new date and time.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        try {
            $this->posts->reschedule($row, SocialPosts::publishAt((string) $request->input('publishAt'), $row->platform));
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The time could not be changed. Try again in a moment.'));
        }

        return $this->ok(['post' => $row->toCalendar()], 'Moved to '.$row->toCalendar()['whenLabel'].'.');
    }

    public function destroy(Request $request, int $post): JsonResponse
    {
        $row = $this->own($request, $post);
        try {
            $said = $this->posts->cancel($row);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'It could not be taken back. Try again in a moment.'));
        }

        return $this->ok(['post' => $row->toCalendar()], $said);
    }

    /** @return list<array<string, mixed>> */
    private function rows(User $user): array
    {
        return $this->posts->calendar($user)->map(fn (SocialPost $p) => $p->toCalendar())->values()->all();
    }

    private function own(Request $request, int $id): SocialPost
    {
        return SocialPost::where('user_id', $request->user()->id)->findOrFail($id);
    }
}

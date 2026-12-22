<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Services\Media\MediaStorage;
use App\Services\Meet\RecordedWebinars;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Videos put online: a recording or an edited video, uploaded from the
 * person's computer into their library (MediaController's chunked upload,
 * counted toward their storage), gets a link anyone can watch it at
 * (/v/{token}) and a player other websites can show (/embed/v/{token}). Any
 * plan may do it.
 *
 *   store    {media}: the uploaded library video goes online (its link is made once, and kept)
 *   destroy  the video is deleted from the library, its links stop working, and its space is free again
 */
class OnlineVideoController extends Controller
{
    use JsonEnvelope;

    public function store(Request $request): JsonResponse
    {
        $media = $this->ownVideo($request, $request->input('media'));
        if (! $media) {
            return $this->fail('That video was not found. Upload it again.', 404);
        }
        if (! $media->shareToken) {
            $media->forceFill(['shareToken' => Str::random(32)])->save();
        }

        return $this->ok($media->toOnline(), 'It’s online. Anyone with the link can watch it.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $media = $this->ownVideo($request, $id);
        if (! $media || ! $media->shareToken) {
            return $this->fail('That video was not found.', 404);
        }
        if ($webinar = RecordedWebinars::usedBy($media)) {
            return $this->fail(RecordedWebinars::usedByMessage($webinar), 409);
        }
        $freed = (int) $media->sizeBytes;
        $media->removeFromLibrary();

        return $this->ok(['freedBytes' => $freed], 'Deleted. Its link no longer works ('.MediaStorage::humanBytes($freed).' freed).');
    }

    /** One of the signed-in person's own ready videos, or null. */
    private function ownVideo(Request $request, mixed $id): ?MeetMedia
    {
        if (! is_numeric($id)) {
            return null;
        }

        return MeetMedia::active()->forUser($request->user()->id)->ready()->where('kind', 'video')->whereKey((int) $id)->first();
    }
}

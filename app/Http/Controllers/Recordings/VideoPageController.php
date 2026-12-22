<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Support\JoinBrand;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A video its owner put online (OnlineVideoController), for anyone with the
 * link: no sign-in, never in search (noindex). The link is the video's
 * shareToken (32 random characters), so it can't be guessed.
 *
 *   show   /v/{token}         its page: the player, its title, the owner's brand (App\Support\JoinBrand)
 *   file   /v/{token}/video   the file: on the bucket, a redirect to an address of it there (the bytes never pass
 *                             through this app, and the player asks for just the parts it plays); on a local disk
 *                             (development) the file itself, in parts (range requests)
 *   embed  /embed/v/{token}   the player alone, for an <iframe>: any website may show it (frame-ancestors *),
 *                             while the watch page (with its brand and Copy link) may only be framed by Meetly
 */
class VideoPageController extends Controller
{
    /** The address of the file in the bucket works this long: longer than anyone watches one video. */
    private const READ_HOURS = 12;

    public function show(string $token): Response
    {
        $media = $this->find($token);
        abort_unless($media !== null, 404);
        $brand = JoinBrand::for(User::find($media->usersId));

        return response()->view('videos.show', $this->page($media) + ['brand' => $brand])
            ->header('Content-Security-Policy', "frame-ancestors 'self'")
            ->header('X-Frame-Options', 'SAMEORIGIN');
    }

    public function embed(string $token): Response
    {
        $media = $this->find($token);
        abort_unless($media !== null, 404);

        return response()->view('videos.embed', $this->page($media))
            ->header('Content-Security-Policy', 'frame-ancestors *');
    }

    public function file(Request $request, string $token): Response
    {
        $media = $this->find($token);
        abort_unless($media !== null && $media->path, 404);
        $mime = str_starts_with((string) $media->mime, 'video/') ? (string) $media->mime : 'video/mp4';

        if (MediaStorage::onBucket()) {
            $url = MediaStorage::disk()->temporaryUrl($media->path, now()->addHours(self::READ_HOURS), ['ResponseContentType' => $mime]);

            // asked again after 10 minutes at most, so a page left open gets a fresh address
            return redirect()->away($url)->header('Cache-Control', 'private, max-age=600');
        }

        $response = MediaStorage::serve($request, $media->path, $mime, null, 'public, max-age=3600');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** The online video with this link, while it and its owner's account are there; null otherwise. */
    private function find(string $token): ?MeetMedia
    {
        $media = MeetMedia::active()->ready()->where('kind', 'video')->where('shareToken', $token)->first();
        $owner = $media ? User::find($media->usersId) : null;

        return $owner && ! $owner->isSuspended() ? $media : null;
    }

    /**
     * @return array{media: MeetMedia, title: string, poster: ?string, fileUrl: string, watchUrl: string, embedUrl: string}
     */
    private function page(MeetMedia $media): array
    {
        return [
            'media' => $media,
            'title' => pathinfo((string) $media->name, PATHINFO_FILENAME) ?: 'Video',
            'poster' => MediaStorage::assetUrl($media->thumbPath),
            'fileUrl' => (string) $media->watchFileUrl(),
            'watchUrl' => (string) $media->watchUrl(),
            'embedUrl' => (string) $media->embedUrl(),
        ];
    }
}

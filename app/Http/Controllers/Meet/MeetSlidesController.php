<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Services\Meet\MeetSlides;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Presentations for the room's stage (the host's room page, signed in): a
 * Google Slides link → the deck as a PDF in the owner's library
 * (App\Services\Meet\MeetSlides). The room then asks route('meet.media-link')
 * for a link everyone in the meeting can open (public/meet-app/js/meet-slides.js).
 */
class MeetSlidesController extends Controller
{
    use JsonEnvelope;

    public function __construct(private MeetSlides $slides) {}

    /** {link} → the library file (MeetMedia::toLibrary()). */
    public function google(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['link' => 'required|string|max:2000'], [
            'link.required' => 'Paste the Google Slides link first.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so decks can’t be imported right now.', 403);
        }

        try {
            $media = $this->slides->importGoogle($user, (string) $request->input('link'));
        } catch (Throwable $e) {
            $status = SafeErrors::isOwn($e) && $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 500;

            return $this->fail(SafeErrors::say($e, 'The deck could not be imported right now. Try again in a moment.'), $status);
        }

        return $this->ok($media->toLibrary(), 'Imported from Google Slides.');
    }
}

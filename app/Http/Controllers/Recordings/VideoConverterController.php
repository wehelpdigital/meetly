<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Controller;
use App\Models\MeetRecording;
use App\Services\Media\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The video converter (/converter, public/studio-app/js/studio-convert.js), on every plan: it makes videos and
 * sound files smaller or changes their format in the browser. Files are read on the person's computer and the
 * new ones are written there too: nothing is uploaded, so the page only carries where its libraries are.
 *
 * ?recording={id} (Make smaller on the Recordings page and the dashboard) offers that recording first: one of the
 * person's own recordings saved on their computer, found there by meet-rec-files.js.
 */
class VideoConverterController extends Controller
{
    public function __invoke(Request $request): View
    {
        $recording = null;
        if ($request->filled('recording')) {
            $recording = MeetRecording::active()->forUser($request->user()->id)->where('status', 'local')
                ->whereKey((int) $request->query('recording'))->first();
            abort_unless($recording, 404);
        }

        return view('recordings.converter', [
            'config' => [
                'mediabunnyUrl' => MediaStorage::versioned('studio-app/vendor/mediabunny.min.js'),
                'aacEncoderUrl' => MediaStorage::versioned('studio-app/vendor/mediabunny-aac-encoder.min.js'),
                'recording' => $recording ? $this->row($recording) : null,
            ],
        ]);
    }

    /**
     * What meet-rec-files.js needs to find a recording's file on this computer.
     *
     * @return array{id: int, title: string, status: string, ts: int, durationMs: int}
     */
    private function row(MeetRecording $recording): array
    {
        return [
            'id' => $recording->id,
            'title' => $recording->title ?: 'Untitled recording',
            'status' => 'local',
            'ts' => $recording->startedAt()?->getTimestamp() ?? 0,
            'durationMs' => (int) $recording->durationMs,
        ];
    }
}

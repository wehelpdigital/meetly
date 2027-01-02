<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\EditorFrame;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Services\Usage\UsageMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The sound editor (public/studio-app/js/sound-*.js), on every plan. Sounds are opened from the person's
 * computer, recorded from their microphone or made from scratch, and edited in the browser: tracks, cuts,
 * effects, then saved back to the computer. The edits are kept in that browser (IndexedDB). Nothing reaches
 * LemonJuice until the person presses "Save to My sounds": the finished sound then goes into their library
 * (MeetMedia kind "audio", source "sound", through the library's chunked upload, so it counts toward the
 * plan's storage), and the meeting room's Studio offers it on the sound board.
 *
 *   show    the editor (in the app's page; ?frame=1 is the editor itself)
 *   sounds  JSON: the account's own sounds made here, newest first
 */
class SoundEditorController extends Controller
{
    use EditorFrame, JsonEnvelope;

    /** The Lucide icons the editor's scripts draw (ic('...')). */
    public const ICONS = [
        'activity', 'arrow-left', 'arrow-left-to-line', 'arrow-right-to-line', 'audio-lines', 'audio-waveform', 'bell', 'check', 'chevron-down', 'chevron-left',
        'chevron-right', 'circle', 'circle-alert', 'circle-check', 'clipboard-paste', 'copy', 'copy-plus', 'disc-3', 'download', 'drum', 'ear',
        'file-audio', 'flip-horizontal-2', 'folder-open', 'gauge', 'git-merge', 'hash', 'headphones', 'info', 'keyboard-music', 'layers', 'library',
        'loader-circle', 'magnet', 'maximize-2', 'mic', 'minus', 'monitor', 'move-horizontal', 'music', 'pause', 'pencil', 'piano', 'play', 'plus',
        'radio', 'redo-2', 'repeat', 'rewind', 'scissors', 'settings-2', 'skip-back', 'skip-forward', 'sliders-horizontal', 'sparkles', 'speaker',
        'square', 'square-split-horizontal', 'timer', 'trash-2', 'triangle-alert', 'undo-2', 'upload', 'volume-1', 'volume-2', 'volume-x',
        'wand-sparkles', 'waves', 'x', 'zoom-in', 'zoom-out',
    ];

    public function show(Request $request, UsageMeter $usage): Response
    {
        return $this->editorPage($request, 'Sound editor', fn (): View => $this->editor($request, $usage));
    }

    /** JSON: the sounds this account made in the editor and saved to its library. */
    public function sounds(Request $request): JsonResponse
    {
        $rows = MeetMedia::active()->forUser($request->user()->id)->ready()
            ->where('kind', 'audio')->where('source', 'sound')
            ->orderByDesc('id')->limit(200)->get();

        return $this->ok($rows->map(fn (MeetMedia $m) => self::row($m))->values()->all());
    }

    /**
     * One saved sound, as the editor lists it.
     *
     * @return array{id: int, name: string, duration: float|null, size: int, sizeLabel: string, url: string, createdAt: string|null}
     */
    public static function row(MeetMedia $media): array
    {
        return [
            'id' => (int) $media->id,
            'name' => (string) $media->name,
            'duration' => $media->durationSeconds(),
            'size' => (int) $media->sizeBytes,
            'sizeLabel' => $media->humanSize(),
            'url' => $media->fileUrl(),
            'createdAt' => $media->created_at?->format('M j, Y g:i A'),
        ];
    }

    /** The editor's own page (sounds/editor), for the frame the app's page shows it in. */
    private function editor(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();

        return view('sounds.editor', [
            'config' => [
                'plan' => (string) $user->currentPlan()['name'],
                'storage' => ['used' => $usage->storageUsedBytes($user), 'cap' => $usage->storageCapBytes($user)],
                'routes' => [
                    'back' => route('dashboard'),
                    'sounds' => route('sounds.list'),
                    'action' => route('media.action'),
                    'storage' => route('billing.index').'#storage',
                    'videoEditor' => route('editor'),
                    'uploadStart' => route('media.upload.start'),
                    'uploadChunk' => route('media.upload.chunk'),
                    'uploadFinish' => route('media.upload.finish'),
                    'uploadAbort' => route('media.upload.abort'),
                ],
                'csrfUrl' => route('meet.csrf'),
            ],
            'icons' => self::icons(),
        ]);
    }

    /** @return array<string, string> each icon's inner SVG */
    private static function icons(): array
    {
        return array_combine(self::ICONS, array_map(
            fn (string $name) => trim((string) preg_replace('/^.*?<svg[^>]*>|<\/svg>.*$/s', '', svg('lucide-'.$name)->contents())),
            self::ICONS,
        ));
    }
}

<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\EditorFrame;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Concerns\PageOrigin;
use App\Http\Controllers\Controller;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Ai\AiClipFinder;
use App\Services\Cloud\CloudSave;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetThemes;
use App\Services\Mother\MotherAdmin;
use App\Services\Streaming\FacebookUploads;
use App\Services\Streaming\SocialPosts;
use App\Services\Streaming\YouTubeUploads;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Throwable;

/**
 * The video editor (public/studio-app/js/studio-editor*.js), on every plan.
 * It opens videos from the person's computer, edits them in the browser and
 * writes the finished MP4 back to that computer: nothing is uploaded to
 * Meetly unless the person asks (Also put it online, once it is saved: it
 * goes into their library and gets a link, OnlineVideoController), and the
 * edits themselves are kept in the browser. On a plan whose recordings carry
 * the Meetly mark (Free), the saved videos carry it too.
 *
 *   show   the editor; with a recording's id it offers that recording first
 *   cloud    POST {step, upload}: a finished video goes from the browser to the
 *            person's Google Drive or Dropbox, with the steps of
 *            RecordingCloudController (start, token, done, failed)
 *   youtube  POST {step, upload}: the same to one of their YouTube channels
 *            (YouTubeUploads): start {channel, title, description, privacy,
 *            forKids, bytes, publishAt?}, done {fileId: the video's id}, failed; and
 *            channels (no upload), the channels connected by now; thumbnail
 *            {post} with the picture as the body, once it is up
 *   facebook POST {step, upload}: the same to one of their Facebook Pages
 *            (FacebookUploads), the file passing through Meetly in pieces:
 *            start {page, title, description, publishAt?, bytes}, piece
 *            {start} with the bytes as the body, done, failed; pages; thumbnail
 * Both keep what they posted in the post calendar (PostCalendarController).
 * AI clips (AiClipsController) is offered on the plans that have it.
 */
class VideoEditorController extends Controller
{
    use EditorFrame, JsonEnvelope, PageOrigin;

    /** The Lucide icons the editor's scripts draw (ic('...') and their icon lists). */
    public const ICONS = [
        'arrow-left', 'arrow-left-to-line', 'arrow-right', 'arrow-right-to-line', 'arrow-up', 'audio-lines', 'audio-waveform', 'badge-check', 'bell', 'blend', 'bold', 'brackets',
        'bring-to-front', 'camera', 'captions', 'case-upper', 'check', 'chevron-down', 'chevron-left', 'chevron-right', 'circle-alert', 'circle-check',
        'circle', 'circle-question-mark', 'clapperboard', 'clock', 'clipboard', 'cloud-check', 'cloud-upload', 'copy', 'copy-plus', 'crop', 'crosshair', 'diamond', 'dices', 'download',
        'eye', 'eye-off', 'file-video', 'film', 'flag', 'flip-horizontal-2', 'flip-vertical-2', 'focus', 'fold-horizontal', 'folder', 'folder-open', 'folder-search', 'frame', 'gallery-horizontal-end', 'globe', 'grid-3x3',
        'image', 'import', 'info', 'instagram', 'italic', 'layers', 'layers-plus', 'link', 'loader-circle', 'lock', 'lock-open', 'magnet', 'maximize', 'megaphone', 'message-circle', 'mic', 'minus', 'monitor', 'mouse-pointer-click',
        'move-horizontal', 'music', 'calendar-clock', 'facebook', 'paint-roller', 'paintbrush', 'palette', 'party-popper', 'pause', 'pencil', 'pipette', 'play', 'plus', 'proportions', 'radio', 'redo-2',
        'refresh-cw', 'repeat', 'replace', 'rotate-ccw', 'rotate-cw', 'scan-eye', 'scan-face', 'scissors', 'scissors-line-dashed', 'send', 'send-to-back', 'shapes', 'skip-back', 'skip-forward', 'sliders-horizontal', 'smartphone',
        'snowflake', 'sparkles', 'spotlight', 'square', 'square-plus', 'square-split-horizontal', 'star', 'sticker', 'text-align-center', 'text-align-end',
        'text-align-start', 'thumbs-up', 'trash-2', 'triangle-alert', 'type', 'undo-2', 'unlink', 'unplug', 'upload', 'user-plus', 'volume-2', 'volume-x', 'wand-sparkles', 'x', 'youtube', 'zoom-in', 'zoom-out',
    ];

    public function __construct(private CloudSave $cloud, private YouTubeUploads $youtube, private FacebookUploads $facebook, private SocialPosts $posts, private AiClipFinder $aiClips, private MotherAdmin $axis) {}

    public function show(Request $request, UsageMeter $usage, ?int $id = null): Response
    {
        $user = $request->user();
        $onComputer = MeetRecording::active()->forUser($user->id)->where('status', 'local');
        $chosen = null;
        if ($id !== null) {
            // only a recording saved on the computer has a file there to open
            $chosen = (clone $onComputer)->whereKey($id)->first();
            abort_unless($chosen, 404);
        }

        return $this->editorPage($request, 'Video editor', fn (): View => $this->editor($user, $usage, $onComputer, $chosen));
    }

    /**
     * The editor's own page (recordings/edit), for the frame the app's page shows it in.
     *
     * @param  Builder<MeetRecording>  $onComputer
     */
    private function editor(User $user, UsageMeter $usage, Builder $onComputer, ?MeetRecording $chosen): View
    {
        $recordings = (clone $onComputer)->orderByDesc('id')->limit(24)->get();
        $brand = $user->brandSettings();
        $drive = $this->cloud->drive($user);
        $plan = $user->currentPlan();
        $marked = (bool) $plan['watermark'];

        return view('recordings.edit', [
            'config' => [
                'brandName' => (string) $brand['name'],
                'brand' => ['logoUrl' => MediaStorage::assetUrl($brand['logoPath'] ?? null)],
                'themes' => MeetThemes::forOwner($user),
                'fonts' => [...MeetThemes::FONTS, ...MeetThemes::EDITOR_FONTS],
                'recording' => $chosen ? $this->row($chosen) : null,
                'recordings' => $recordings->map(fn (MeetRecording $r) => $this->row($r))->all(),
                // where a finished video can go too (null: nothing connected)
                'drive' => $drive ? ['provider' => $drive->provider, 'name' => $drive->label(), 'account' => $drive->account()] : null,
                // the YouTube channels it can be uploaded to (connected in Settings › Live streaming)
                'youtube' => $this->youtube->channels($user),
                // and the Facebook Pages it can be posted on (connected there too)
                'facebook' => $this->facebook->pages($user),
                // Also put it online (meet-online.js): where it is uploaded, and the room left for it
                'online' => RecordingController::putOnline($user, $usage) + ['list' => route('recordings.index').'#online'],
                // the plan's videos carry the Meetly mark (Free), as its recordings and live videos do
                'watermark' => $marked,
                'plan' => (string) $plan['name'],
                // the account's decks made in Meetly, to put on the video as layers (every plan)
                'decks' => ['list' => route('decks.list'), 'page' => route('decks.index')],
                // AI clips and captions: the plan has them, how the AI runs (Settings › AI), the AI credits left (studio-aiclips.js)
                'aiClips' => $this->aiClips->forEditor($user),
                // LemonJuice admins only: Schedule in DS AXIS (Studio's Scheduler there; studio-axis.js), when the link is set up
                'axis' => $user->isAdmin() && $this->axis->configured() ? ['url' => route('editor.axis')] : null,
                'routes' => [
                    'back' => route('recordings.index'),
                    'cloud' => route('editor.cloud'),
                    'youtube' => route('editor.youtube'),
                    'facebook' => route('editor.facebook'),
                    'aiClips' => route('editor.ai-clips'),
                    // Sound › Sounds: Make your own sound, and the sounds saved from it to the library (My sounds)
                    'soundEditor' => route('sounds.editor'),
                    'mySounds' => route('sounds.list'),
                    'billing' => route('billing.index').'#plans',
                    // AI credits: buy more, and how the AI runs (LemonJuice's, an own key, or the AI on the computer)
                    'aiCredits' => route('billing.index').'#ai-credits',
                    'aiSettings' => route('settings.index').'#ai',
                    'posts' => route('posts.index'),
                    // where Google Drive or Dropbox is connected (null: Meetly has neither set up), and YouTube
                    'connectCloud' => CloudSave::offered() ? route('cloud.index') : null,
                    'connectYouTube' => route('streaming.index').'#youtube',
                    'connectFacebook' => route('streaming.index').'#facebook',
                    'upgrade' => $marked ? route('billing.index').'#plans' : null,
                ],
            ],
            'icons' => self::icons(),
            // baybayin (stickers) is drawn in Noto Sans Tagalog
            'fontsUrl' => MeetThemes::fontsUrl([...MeetThemes::EDITOR_FONTS, 'Noto Sans Tagalog']),
        ]);
    }

    public function cloud(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so videos can’t be sent right now.', 403);
        }
        $drive = $this->cloud->drive($user);
        if (! $drive) {
            return $this->fail('Connect Google Drive or Dropbox first, in Settings › Recordings.', 409);
        }
        $v = Validator::make($request->all(), [
            'step' => 'required|in:start,token,done,failed',
            'upload' => 'required|alpha_dash:ascii|max:60',
            'bytes' => 'required_if:step,start|integer|min:1|max:'.CloudSave::MAX_BYTES,
            'name' => 'nullable|string|max:255',
            'fileId' => 'nullable|string|max:200',
            'id' => 'nullable|string|max:200',
            'path' => 'nullable|string|max:1000',
            'size' => 'nullable|integer|min:0',
        ], ['bytes.required_if' => 'How big is the file?']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $upload = (string) $request->input('upload');

        try {
            return match ((string) $request->input('step')) {
                'start' => $this->ok($this->cloud->startEdited($drive, $upload, (string) ($request->input('name') ?: 'Edited video'), (int) $request->input('bytes'), $this->origin($request))),
                'token' => $this->ok($this->cloud->editedToken($drive, $upload)),
                'done' => $this->ok(['cloud' => $this->cloud->editedDone($drive, $upload, $request->only(['fileId', 'id', 'path', 'size']))], 'Saved to '.$drive->label().'.'),
                // the page tells the person itself; nothing is kept about it
                default => $this->ok(),
            };
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'Saving to '.$drive->label().' did not work. Try again in a moment.'));
        }
    }

    public function youtube(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so videos can’t be sent right now.', 403);
        }
        $v = Validator::make($request->all(), [
            'step' => 'required|in:channels,start,done,failed,thumbnail',
            'upload' => 'required_if:step,start,done,failed|nullable|alpha_dash:ascii|max:60',
            'channel' => 'required_if:step,start|integer',
            'bytes' => 'required_if:step,start|integer|min:1|max:'.YouTubeUploads::MAX_BYTES,
            'title' => 'required_if:step,start|nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'privacy' => 'required_if:step,start|nullable|in:'.implode(',', YouTubeUploads::PRIVACY),
            'forKids' => 'nullable|boolean',
            'fileId' => 'required_if:step,done|nullable|string|max:200',
            'publishAt' => 'nullable|string|max:40',
            'post' => 'required_if:step,thumbnail|nullable|integer',
        ], [
            'channel.required_if' => 'Choose the YouTube channel.',
            'bytes.required_if' => 'How big is the file?',
            'title.required_if' => 'Give the video a title.',
            'privacy.in' => 'Choose who can watch it: private, unlisted or public.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $upload = (string) $request->input('upload');

        try {
            return match ((string) $request->input('step')) {
                // again, after the person connected a channel in another tab
                'channels' => $this->ok($this->youtube->channels($user)),
                'start' => $this->ok($this->youtube->start($user, (int) $request->input('channel'), $upload, [
                    'title' => (string) $request->input('title'),
                    'description' => (string) $request->input('description', ''),
                    'privacy' => (string) $request->input('privacy'),
                    'forKids' => $request->boolean('forKids'),
                    'publishAt' => SocialPosts::publishAt($request->input('publishAt'), 'youtube'),
                ], (int) $request->input('bytes'), $this->origin($request))),
                'done' => $this->ok(['cloud' => $this->youtube->done($user, $upload, (string) $request->input('fileId'))], 'It’s on YouTube.'),
                'thumbnail' => $this->thumbnail($request),
                // the page tells the person itself; nothing is kept about it
                default => $this->ok(),
            };
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'Uploading to YouTube did not work. Try again in a moment.'));
        }
    }

    public function facebook(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so videos can’t be sent right now.', 403);
        }
        $v = Validator::make($request->all(), [
            'step' => 'required|in:pages,start,piece,done,failed,thumbnail',
            'upload' => 'required_if:step,start,piece,done,failed|nullable|alpha_dash:ascii|max:60',
            'page' => 'required_if:step,start|integer',
            'bytes' => 'required_if:step,start|integer|min:1|max:'.FacebookUploads::MAX_BYTES,
            'title' => 'required_if:step,start|nullable|string|max:150',
            'description' => 'nullable|string|max:5000',
            'publishAt' => 'nullable|string|max:40',
            'start' => 'required_if:step,piece|nullable|integer|min:0',
            'post' => 'required_if:step,thumbnail|nullable|integer',
        ], [
            'page.required_if' => 'Choose the Facebook Page.',
            'bytes.required_if' => 'How big is the file?',
            'title.required_if' => 'Give the video a title.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $upload = (string) $request->input('upload');

        try {
            return match ((string) $request->input('step')) {
                'pages' => $this->ok($this->facebook->pages($user)),
                'start' => $this->ok($this->facebook->start($user, (int) $request->input('page'), $upload, [
                    'title' => (string) $request->input('title'),
                    'description' => (string) $request->input('description', ''),
                    'publishAt' => SocialPosts::publishAt($request->input('publishAt'), 'facebook'),
                ], (int) $request->input('bytes'))),
                'piece' => $this->ok($this->facebook->piece($user, $upload, (int) $request->input('start'), (string) $request->getContent())),
                'done' => $this->posted($this->facebook->done($user, $upload)),
                'thumbnail' => $this->thumbnail($request),
                default => $this->ok($this->facebook->failed($user, $upload)),
            };
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'Posting to Facebook did not work. Try again in a moment.'));
        }
    }

    /** @param  array{publishAt: ?string}  $video */
    private function posted(array $video): JsonResponse
    {
        return $this->ok(['cloud' => $video], $video['publishAt'] ? 'It goes up on Facebook on '.$video['publishAt'].'.' : 'It’s on your Facebook Page.');
    }

    /** The picture (the request's body) for a video already up. */
    private function thumbnail(Request $request): JsonResponse
    {
        $this->posts->thumbnail($request->user(), (int) $request->input('post'), (string) $request->getContent());

        return $this->ok(null, 'The thumbnail is on.');
    }

    /** @return array{id: int, title: string, date: string, duration: string} */
    private function row(MeetRecording $rec): array
    {
        $at = $rec->startedAt();
        $ms = (int) $rec->durationMs;

        return [
            'id' => $rec->id,
            'title' => $rec->title ?: 'Untitled recording',
            'date' => $at ? $at->format('M j, Y g:i A') : '',
            'duration' => $ms > 0 ? RecordingController::clock($ms / 1000) : '',
        ];
    }

    /** @return array<string, string> each icon's shapes, without its <svg> around them */
    private static function icons(): array
    {
        return array_combine(self::ICONS, array_map(
            fn (string $name) => trim((string) preg_replace('/^.*?<svg[^>]*>|<\/svg>.*$/s', '', svg('lucide-'.$name)->contents())),
            self::ICONS,
        ));
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Concerns\EditorFrame;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\Deck;
use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Decks\DeckDocument;
use App\Services\Decks\DeckIcons;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetThemes;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Presentation decks made in Meetly, on every plan (App\Models\Deck).
 *
 *   index      GET    /decks                  the Decks page: a card for each deck, a new one in a chosen size
 *   list       GET    /decks/list             JSON, for the meeting's Studio and the video editor: every deck with its first slide
 *   store      POST   /decks                  {name?, size: desktop|mobile|square|portrait|classic|custom, width?, height?, doc?}
 *   edit       GET    /decks/{id}/edit        the deck editor (public/deck-app/js) in the app's page; ?frame=1 is the editor itself
 *   show       GET    /decks/{id}             JSON: the deck and its slides (the video editor and the Studio open it like this)
 *   update     PUT    /decks/{id}             {name?} and/or {doc, version}: a save from the editor, refused (409) when
 *                                             another window saved since (the version it started from is no longer the deck's)
 *   duplicate  POST   /decks/{id}/duplicate   a copy, "… (copy)"
 *   destroy    DELETE /decks/{id}             gone, with the pictures only it used
 *   image      POST   /decks/{id}/images      {file}: a picture or GIF for its slides, into the library (counted as storage)
 *   icons      GET    /decks/icons            every icon a slide can show (DeckIcons)
 *   play       GET    /deck/{token}           (no login) the slides, for the meeting room's guests who see the deck on the stage
 */
class DecksController extends Controller
{
    use EditorFrame, JsonEnvelope;

    private const IMAGE_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    /** The most a picture or GIF on a slide may be. */
    private const IMAGE_BYTES = 15 * 1024 * 1024;

    /** The icons of the editor's own buttons (svg inner drawings, like the video editor's). */
    public const ICONS = [
        'align-center-horizontal', 'align-center-vertical', 'align-end-horizontal', 'align-end-vertical', 'align-start-horizontal', 'align-start-vertical',
        'arrow-left', 'arrow-up-right', 'bold', 'bring-to-front', 'chart-column', 'check', 'chevron-down', 'chevron-left', 'chevron-right', 'circle-alert',
        'clipboard-paste', 'cloud-check', 'copy', 'copy-plus', 'droplet', 'expand', 'eye', 'eye-off', 'file-plus', 'grid-2x2', 'image', 'image-play',
        'italic', 'layers', 'layout-template', 'list', 'list-ordered', 'loader-circle', 'lock', 'lock-open', 'maximize', 'minus', 'monitor', 'move-diagonal',
        'notebook-pen', 'paintbrush', 'palette', 'play', 'plus', 'presentation', 'redo-2', 'rotate-cw', 'search', 'send-to-back', 'shapes', 'smartphone',
        'smile', 'sparkles', 'square', 'sticky-note', 'strikethrough', 'table', 'text-align-center', 'text-align-end', 'text-align-start', 'trash-2',
        'triangle-alert', 'type', 'underline', 'undo-2', 'upload', 'wand-sparkles', 'x', 'zoom-in', 'zoom-out', 'arrow-down', 'arrow-up', 'grip-vertical',
        'panel-left', 'keyboard', 'spline', 'star', 'magnet', 'ruler',
        'flip-horizontal-2', 'flip-vertical-2', 'align-horizontal-distribute-center', 'align-vertical-distribute-center', 'timer', 'arrow-right',
        'film', 'sticker', 'ellipsis', 'minimize-2', 'circle-help', 'heading', 'refresh-cw', 'gallery-horizontal-end',
    ];

    public function __construct(private UsageMeter $usage) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('app.decks', [
            'decks' => $this->listFor($user),
            'sizes' => DeckDocument::SIZES,
            'max' => Deck::MAX_PER_ACCOUNT,
            'brand' => $this->brandFor($user),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        return $this->ok(['decks' => $this->listFor($request->user()), 'page' => route('decks.index')]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $v = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:120'],
            'size' => ['required', Rule::in([...array_keys(DeckDocument::SIZES), 'custom'])],
            'width' => ['required_if:size,custom', 'nullable', 'integer', 'min:'.DeckDocument::MIN_SIDE, 'max:'.DeckDocument::MAX_SIDE],
            'height' => ['required_if:size,custom', 'nullable', 'integer', 'min:'.DeckDocument::MIN_SIDE, 'max:'.DeckDocument::MAX_SIDE],
            'doc' => ['nullable', 'array'],
        ], [
            'size.required' => 'Choose the deck’s size.',
            'size.in' => 'Choose the deck’s size.',
            'width.*' => 'A custom size is '.DeckDocument::MIN_SIDE.' to '.DeckDocument::MAX_SIDE.' pixels each way.',
            'height.*' => 'A custom size is '.DeckDocument::MIN_SIDE.' to '.DeckDocument::MAX_SIDE.' pixels each way.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if (Deck::where('user_id', $user->id)->count() >= Deck::MAX_PER_ACCOUNT) {
            return $this->fail('You can keep '.Deck::MAX_PER_ACCOUNT.' decks. Delete one first.', 409);
        }
        if ($this->tooBig($request)) {
            return $this->fail('That deck is too big to save.', 413);
        }
        $size = $request->input('size');
        [$width, $height] = $size === 'custom'
            ? [(int) $request->input('width'), (int) $request->input('height')]
            : [DeckDocument::SIZES[$size]['width'], DeckDocument::SIZES[$size]['height']];
        $doc = is_array($request->input('doc')) ? DeckDocument::clean($request->input('doc'), $user->id) : DeckDocument::blank();

        $deck = Deck::create([
            'user_id' => $user->id,
            'name' => $this->name($request->input('name')) ?? 'Untitled deck',
            'width' => $width,
            'height' => $height,
            'doc' => $doc,
            'slide_count' => count($doc['slides']),
            'version' => 1,
            'play_token' => Deck::newToken(),
        ]);

        return $this->ok($deck->toClient(true), 'Deck made.');
    }

    public function edit(Request $request, int $deck): Response
    {
        $row = $this->own($request, $deck);
        abort_unless($row !== null, 404);

        return $this->editorPage($request, $row->name.' · Decks', fn (): View => $this->editor($request->user(), $row));
    }

    /** The editor's own page (decks/edit), for the frame the app's page shows it in. */
    private function editor(User $user, Deck $row): View
    {
        return view('decks.edit', [
            'fontsUrl' => MeetThemes::fontsUrl(MeetThemes::EDITOR_FONTS),
            'icons' => $this->uiIcons(),
            'config' => [
                'deck' => $row->toClient(),
                'doc' => $row->doc,
                'fonts' => [...MeetThemes::FONTS, ...MeetThemes::EDITOR_FONTS],
                'brand' => $this->brandFor($user),
                'limits' => ['slides' => DeckDocument::MAX_SLIDES, 'elements' => DeckDocument::MAX_ELEMENTS, 'imageBytes' => self::IMAGE_BYTES, 'docBytes' => DeckDocument::MAX_BYTES],
                'routes' => [
                    'save' => route('decks.update', $row->id),
                    'image' => route('decks.images', $row->id),
                    'icons' => route('decks.icons'),
                    'back' => route('decks.index'),
                    'meetings' => route('meetings.index'),
                ],
            ],
        ]);
    }

    public function show(Request $request, int $deck): JsonResponse
    {
        $row = $this->own($request, $deck);

        return $row ? $this->ok(['deck' => $row->toClient(), 'doc' => $row->doc]) : $this->fail('That deck was not found.', 404);
    }

    public function update(Request $request, int $deck): JsonResponse
    {
        $row = $this->own($request, $deck);
        if (! $row) {
            return $this->fail('That deck was not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:120'],
            'doc' => ['nullable', 'array'],
            'version' => ['required_with:doc', 'nullable', 'integer'],
        ], ['version.required_with' => 'Reload the deck and try again.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ($this->tooBig($request)) {
            return $this->fail('This deck is too big to save. Take out some slides or pictures.', 413);
        }
        $name = $this->name($request->input('name'));
        $doc = $request->input('doc');
        if ($name === null && ! is_array($doc)) {
            return $this->fail('Nothing to save.');
        }

        $saved = DB::transaction(function () use ($row, $name, $doc, $request): ?Deck {
            $fresh = Deck::whereKey($row->id)->lockForUpdate()->first();
            if (is_array($doc) && (int) $request->input('version') !== $fresh->version) {
                return null;
            }
            if ($name !== null) {
                $fresh->name = $name;
            }
            if (is_array($doc)) {
                $clean = DeckDocument::clean($doc, $fresh->user_id);
                $fresh->doc = $clean;
                $fresh->slide_count = count($clean['slides']);
            }
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });
        if (! $saved) {
            return response()->json([
                'success' => false,
                'message' => 'This deck was changed in another window. Reload it to see the latest version.',
                'version' => (int) Deck::whereKey($row->id)->value('version'),
            ], 409);
        }

        return $this->ok($saved->toClient(), 'Saved.');
    }

    public function duplicate(Request $request, int $deck): JsonResponse
    {
        $user = $request->user();
        $row = $this->own($request, $deck);
        if (! $row) {
            return $this->fail('That deck was not found.', 404);
        }
        if (Deck::where('user_id', $user->id)->count() >= Deck::MAX_PER_ACCOUNT) {
            return $this->fail('You can keep '.Deck::MAX_PER_ACCOUNT.' decks. Delete one first.', 409);
        }
        $copy = $row->replicate(['play_token', 'version']);
        $copy->name = mb_substr($row->name, 0, 112).' (copy)';
        $copy->version = 1;
        $copy->play_token = Deck::newToken();
        $copy->save();

        return $this->ok($copy->toClient(true), 'Deck copied.');
    }

    public function destroy(Request $request, int $deck): JsonResponse
    {
        $row = $this->own($request, $deck);
        if (! $row) {
            return $this->fail('That deck was not found.', 404);
        }
        $paths = $this->picturePaths($row);
        $row->delete();
        // its pictures go too, unless another of the account's decks shows them
        $used = [];
        if ($paths) {
            Deck::where('user_id', $row->user_id)->select(['id', 'doc'])->lazyById(50)->each(function (Deck $other) use ($paths, &$used) {
                $raw = str_replace('\/', '/', (string) $other->getRawOriginal('doc'));
                foreach ($paths as $path) {
                    if (str_contains($raw, $path)) {
                        $used[$path] = true;
                    }
                }
            });
        }
        foreach (array_diff($paths, array_keys($used)) as $path) {
            MeetMedia::active()->forUser($row->user_id)->where('source', 'deck')->where('path', $path)->get()->each(function (MeetMedia $media) {
                MediaStorage::delete($media->path);
                $media->update(['delete_status' => 'deleted']);
            });
        }

        return $this->ok(null, 'Deck deleted.');
    }

    public function image(Request $request, int $deck): JsonResponse
    {
        $user = $request->user();
        $row = $this->own($request, $deck);
        if (! $row) {
            return $this->fail('That deck was not found.', 404);
        }
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->fail('Choose a picture to upload.');
        }
        $mime = (string) $file->getMimeType();
        if (! isset(self::IMAGE_MIMES[$mime]) || @getimagesize($file->getRealPath()) === false) {
            return $this->fail('Use a JPG, PNG, WebP or GIF picture.');
        }
        $size = (int) $file->getSize();
        if ($size > self::IMAGE_BYTES) {
            return $this->fail('That picture is too big: the most is '.MediaStorage::humanBytes(self::IMAGE_BYTES).'.', 413);
        }
        if (! $this->usage->canStore($user, $size)) {
            return $this->fail('Your library is full ('.MediaStorage::humanBytes($this->usage->storageCapBytes($user)).' on the '.$user->currentPlan()['name'].' plan). Delete old files, or add more storage under Billing.', 413);
        }
        [$width, $height] = getimagesize($file->getRealPath()) ?: [0, 0];
        $path = MediaStorage::newPath($user->id, self::IMAGE_MIMES[$mime], 'decks');
        try {
            MediaStorage::putLocalFile($path, $file->getRealPath(), $mime);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The picture could not be saved. Try again in a moment.'), 500);
        }
        $media = MeetMedia::create([
            'usersId' => $user->id,
            'kind' => 'image',
            'source' => 'deck',
            'name' => mb_substr((string) $file->getClientOriginalName(), 0, 190) ?: 'Picture',
            'path' => $path,
            'mime' => $mime,
            'sizeBytes' => $size,
            'width' => (int) $width,
            'height' => (int) $height,
            'status' => 'ready',
            'meta' => ['deckId' => $row->id],
            'delete_status' => 'active',
        ]);

        return $this->ok(['src' => self::src($path), 'mid' => $media->id, 'width' => (int) $width, 'height' => (int) $height, 'gif' => $mime === 'image/gif'], 'Uploaded.');
    }

    public function icons(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Done', 'data' => DeckIcons::all()])
            ->header('Cache-Control', 'private, max-age=86400');
    }

    /** The slides, for whoever sees the deck on a meeting's stage (no login: the token is the key). */
    public function play(string $token): JsonResponse
    {
        $deck = Deck::where('play_token', $token)->first();
        abort_unless($deck !== null, 404);

        return response()->json([
            'id' => $deck->id,
            'name' => $deck->name,
            'w' => $deck->width,
            'h' => $deck->height,
            'version' => $deck->version,
            'doc' => $deck->doc,
        ])->header('Cache-Control', 'public, max-age=3600')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    // ------------------------------------------------------------------

    /** A picture's address in a deck (same site, so the stage that draws it can still be recorded). */
    public static function src(string $path): string
    {
        return '/media/asset?p='.$path;
    }

    private function own(Request $request, int $id): ?Deck
    {
        return Deck::where('user_id', $request->user()->id)->find($id);
    }

    /** @return list<array<string, mixed>> */
    private function listFor(User $user): array
    {
        return Deck::where('user_id', $user->id)->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->map(fn (Deck $deck) => $deck->toClient(true))->all();
    }

    private function name(mixed $name): ?string
    {
        $name = trim(strip_tags((string) $name));

        return $name !== '' ? mb_substr($name, 0, 120) : null;
    }

    private function tooBig(Request $request): bool
    {
        return strlen((string) $request->getContent()) > DeckDocument::MAX_BYTES;
    }

    /** @return list<string> the library paths of the deck's pictures */
    private function picturePaths(Deck $deck): array
    {
        preg_match_all('#/media/asset\?p=(media/[A-Za-z0-9/_.\-]+)#', (string) json_encode($deck->doc, JSON_UNESCAPED_SLASHES), $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * The account's brand, for the "Your brand" theme of the ready-made slides.
     *
     * @return array{name: string, primary: string, accent: string, logo: ?string}
     */
    private function brandFor(User $user): array
    {
        $brand = $user->brandSettings();

        return [
            'name' => (string) ($brand['name'] ?? $user->name),
            'primary' => (string) ($brand['primary'] ?? '#6E5BFF'),
            'accent' => (string) ($brand['accent'] ?? '#FF5C4D'),
            'logo' => $this->logoSrc($user, $brand['logoPath'] ?? null),
        ];
    }

    /** The account's logo, when it is one of its own pictures a deck may show. */
    private function logoSrc(User $user, mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        $src = self::src($path);

        return DeckDocument::ownPicture($src, $user->id) ? $src : null;
    }

    /** @return array<string, string> */
    private function uiIcons(): array
    {
        $out = [];
        foreach (self::ICONS as $name) {
            try {
                $out[$name] = trim((string) preg_replace('/^.*?<svg[^>]*>|<\/svg>.*$/s', '', svg('lucide-'.$name)->contents()));
            } catch (Throwable) {
                $out[$name] = '';
            }
        }

        return $out;
    }
}

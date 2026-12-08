<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetBoardOp;
use App\Models\MeetMedia;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Working together in a room (/api/meet/v1, no login: X-Meet-Peer +
 * X-Meet-Secret like the room's other live calls):
 *
 *   board     the whiteboard. op = stroke {uid, g, data: {c, w, t, p}} | undo {uid, g} | clear {uid}
 *             | show | hide. Ops are kept in meet_board_ops and reach the other pages through the poll
 *             (and, faster, over the data channels: the browser sends each op both ways). Who may:
 *               show / hide  hosts and co-hosts; in a meeting or talk, guests when settings.guestsScreen;
 *                            in a webinar, whoever may use their camera (on the stage, or the open floor)
 *               draw / undo  hosts and co-hosts; guests when settings.guestsDraw (in a webinar only
 *                            whoever may use their camera); only while the board is on the stage
 *               clear        hosts and co-hosts
 *   file      a file shared in the chat (multipart "file", at most 25 MB): kept as a library file of
 *             the room's OWNER (kind file, source chat), so it counts toward the owner's storage, and
 *             posted as a chat message of kind "file". Guests may when settings.guestsChat and
 *             settings.guestsFiles are on.
 *   download  the shared file through its signed link (route meet-api.file, a day): always as a
 *             download, never shown as a page.
 */
class MeetCollabController extends Controller
{
    use JsonEnvelope;

    /** The most points one stroke may carry (the browser sends a long line in pieces). */
    public const MAX_POINTS = 1200;

    /** The most a stroke's data may weigh (bytes of JSON). */
    public const MAX_STROKE_BYTES = 32768;

    /** The biggest file someone may share in the chat (bytes). */
    public const MAX_FILE_BYTES = 25 * 1024 * 1024;

    /** Files never taken: they run as programs or pages on someone's computer. */
    public const BLOCKED_EXTENSIONS = [
        'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'pif', 'cpl', 'vbs', 'vbe', 'js', 'jse', 'mjs', 'wsf', 'wsh', 'hta',
        'ps1', 'psm1', 'sh', 'bash', 'zsh', 'csh', 'app', 'dmg', 'pkg', 'deb', 'rpm', 'jar', 'apk', 'reg', 'lnk',
        'dll', 'sys', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'php', 'phtml', 'phar', 'asp',
        'aspx', 'jsp', 'cgi', 'pl', 'py', 'rb',
    ];

    /** Mime types a shared file keeps when it is downloaded; anything else goes out as application/octet-stream. */
    public const SAFE_MIMES = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain', 'text/csv',
        'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'video/mp4', 'video/webm', 'application/zip',
    ];

    private const ROOM_COLUMNS = ['id', 'usersId', 'code', 'title', 'mode', 'engine', 'settings', 'status',
        'boardOn', 'boardOpId', 'lockedAt', 'delete_status'];

    public function __construct(private UsageMeter $usage) {}

    // ------------------------------------------------------------------
    // board
    // ------------------------------------------------------------------

    public function board(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        $op = is_string($request->input('op')) ? $request->input('op') : '';

        try {
            return match ($op) {
                'show', 'hide' => $this->showBoard($room, $p, $op === 'show'),
                'stroke' => $this->stroke($request, $room, $p),
                'undo' => $this->undo($request, $room, $p),
                'clear' => $this->clear($request, $room, $p),
                default => $this->fail('Unknown whiteboard action.'),
            };
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The whiteboard did not save that. Try again in a moment.'), 500);
        }
    }

    private function showBoard(MeetRoom $room, MeetParticipant $p, bool $on): JsonResponse
    {
        if (! self::canShowBoard($room, $p)) {
            return $this->fail($room->isWebinar() ? 'Only the hosts and the people on the stage can open the whiteboard.' : 'The host turned the whiteboard off for guests.', 403);
        }
        if ((bool) $room->boardOn !== $on) {
            MeetRoom::whereKey($room->id)->update(['boardOn' => $on]);
            MeetRooms::system($room->id, $p->name.($on ? ' opened the whiteboard' : ' closed the whiteboard'));
        }

        return $this->ok(['board' => ['on' => $on, 'last' => (int) $room->boardOpId]]);
    }

    private function stroke(Request $request, MeetRoom $room, MeetParticipant $p): JsonResponse
    {
        if (! self::canDraw($room, $p)) {
            return $this->fail($room->isWebinar() ? 'Only the hosts and the people on the stage can draw.' : 'The host turned drawing off for guests.', 403);
        }
        if (! $room->boardOn) {
            return $this->fail('The whiteboard is closed. Open it to draw.', 409);
        }
        $uid = self::token($request->input('uid'));
        $g = self::token($request->input('g'));
        if ($uid === '' || $g === '') {
            return $this->fail('A stroke needs its uid and g.');
        }
        $data = self::strokeData($request->input('data'));
        if (is_string($data)) {
            return $this->fail($data, str_contains($data, 'too long') ? 413 : 422);
        }

        return $this->ok(['op' => $this->record($room, $p, 'stroke', $uid, $g, $data)]);
    }

    private function undo(Request $request, MeetRoom $room, MeetParticipant $p): JsonResponse
    {
        if (! self::canDraw($room, $p)) {
            return $this->fail('You can’t draw on this whiteboard.', 403);
        }
        $g = self::token($request->input('g'));
        if ($g === '') {
            return $this->fail('Say which line to take back (g).');
        }
        $uid = self::token($request->input('uid')) ?: 'u'.Str::random(14);
        $op = DB::transaction(function () use ($room, $p, $g, $uid) {
            MeetBoardOp::where('roomId', $room->id)->where('kind', 'stroke')->where('g', $g)->where('peerId', $p->peerId)->delete();

            return $this->record($room, $p, 'undo', $uid, $g, null);
        });

        return $this->ok(['op' => $op]);
    }

    private function clear(Request $request, MeetRoom $room, MeetParticipant $p): JsonResponse
    {
        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts can clear the whiteboard.', 403);
        }
        $uid = self::token($request->input('uid')) ?: 'c'.Str::random(14);
        $op = $this->record($room, $p, 'clear', $uid, null, null);
        MeetBoardOp::where('roomId', $room->id)->where('id', '<', $op['id'])->delete();

        return $this->ok(['op' => $op]);
    }

    /**
     * Keeps one op (a retry with the same uid gets the op already kept) and moves the room's
     * boardOpId up to it.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed> the op as the browsers get it
     */
    private function record(MeetRoom $room, MeetParticipant $p, string $kind, string $uid, ?string $g, ?array $data): array
    {
        $same = MeetBoardOp::where('roomId', $room->id)->where('uid', $uid)->first();
        if ($same) {
            return $same->toClient();
        }
        $op = MeetBoardOp::create([
            'roomId' => $room->id,
            'uid' => $uid,
            'g' => $g,
            'peerId' => $p->peerId,
            'kind' => $kind,
            'data' => $data !== null ? json_encode($data, JSON_UNESCAPED_SLASHES) : null,
            'createdAt' => now(),
        ]);
        MeetRoom::whereKey($room->id)->where('boardOpId', '<', $op->id)->update(['boardOpId' => $op->id]);

        return $op->toClient();
    }

    /**
     * A stroke's data checked and cleaned: {c: #rrggbb, w: 0.0005–0.08 of the board's width,
     * t: pen | hl | eraser, p: [x, y, x, y, ...] whole numbers 0–10000}, or why not (a string).
     *
     * @return array{c: string, w: float, t: string, p: list<int>}|string
     */
    private static function strokeData(mixed $data): array|string
    {
        if (! is_array($data)) {
            return 'A stroke needs its data.';
        }
        $json = json_encode($data);
        if ($json === false || strlen($json) > self::MAX_STROKE_BYTES) {
            return 'That line is too long to send in one piece.';
        }
        $colour = is_string($data['c'] ?? null) ? strtolower($data['c']) : '';
        if (! preg_match('/^#[0-9a-f]{6}$/', $colour)) {
            return 'A stroke’s colour is #rrggbb.';
        }
        $tool = $data['t'] ?? 'pen';
        if (! in_array($tool, ['pen', 'hl', 'eraser'], true)) {
            return 'A stroke is drawn with the pen, the highlighter or the eraser.';
        }
        $width = $data['w'] ?? null;
        if (! is_numeric($width) || (float) $width < 0.0005 || (float) $width > 0.08) {
            return 'A stroke’s width is between 0.0005 and 0.08 of the board.';
        }
        $points = $data['p'] ?? null;
        if (! is_array($points) || ! array_is_list($points) || count($points) < 2 || count($points) % 2 !== 0) {
            return 'A stroke has its points as x, y pairs.';
        }
        if (count($points) > self::MAX_POINTS * 2) {
            return 'That line is too long to send in one piece.';
        }
        $clean = [];
        foreach ($points as $v) {
            if (! is_numeric($v)) {
                return 'A stroke’s points are numbers from 0 to 10000.';
            }
            $clean[] = max(0, min(10000, (int) round((float) $v)));
        }

        return ['c' => $colour, 'w' => round((float) $width, 5), 't' => $tool, 'p' => $clean];
    }

    /** Hosts always; a webinar's speakers; a meeting's guests while guests may share their screen. */
    public static function canShowBoard(MeetRoom $room, MeetParticipant $p): bool
    {
        if ($p->isHost()) {
            return true;
        }
        if ($room->isWebinar()) {
            return MeetRooms::canPublish($room, $p);
        }

        return (bool) $room->settingsArray()['guestsScreen'];
    }

    /** Hosts always; guests while settings.guestsDraw is on (in a webinar, only whoever may use their camera). */
    public static function canDraw(MeetRoom $room, MeetParticipant $p): bool
    {
        if ($p->isHost()) {
            return true;
        }
        if (! $room->settingsArray()['guestsDraw']) {
            return false;
        }

        return ! $room->isWebinar() || MeetRooms::canPublish($room, $p);
    }

    // ------------------------------------------------------------------
    // file: share a file in the chat
    // ------------------------------------------------------------------

    public function file(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        $settings = $room->settingsArray();
        if (! $p->isHost() && ! $settings['guestsChat']) {
            return $this->fail('The host turned the chat off for guests.', 403);
        }
        if (! $p->isHost() && ! $settings['guestsFiles']) {
            return $this->fail('The host turned file sharing off for guests.', 403);
        }
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            return $this->fail('Choose a file to share (at most '.MediaStorage::humanBytes(self::MAX_FILE_BYTES).').');
        }
        $size = (int) $file->getSize();
        if ($size <= 0) {
            return $this->fail('That file is empty.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            return $this->fail('That file is too big: the most you can share is '.MediaStorage::humanBytes(self::MAX_FILE_BYTES).'.', 413);
        }
        $name = self::fileName((string) $file->getClientOriginalName());
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            return $this->fail('Files like .'.$ext.' can’t be shared here: they could harm someone’s computer. Zip it or share a PDF instead.', 415);
        }
        $owner = MeetRooms::owner($room);
        if (! $owner) {
            return $this->fail('This meeting can’t take files right now.', 403);
        }
        if (! $this->usage->canStore($owner, $size)) {
            return $this->fail($p->role === 'host'
                ? 'Your storage is full ('.MediaStorage::humanBytes($this->usage->storageCapBytes($owner)).'). Delete old recordings or files, or add storage, to share files.'
                : 'The host’s storage is full, so files can’t be shared in this meeting right now.', 413);
        }
        $uid = is_string($request->input('uid')) ? mb_substr(preg_replace('/[^A-Za-z0-9_\-:.]/', '', $request->input('uid')), 0, 40) : '';
        if ($uid !== '') {
            $same = MeetMessage::where('roomId', $room->id)->where('uid', $uid)->where('peerId', $p->peerId)->first();
            if ($same) {
                return $this->ok(['message' => $same->toClient()]);
            }
        }

        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'));
        $path = MediaStorage::newPath((int) $owner->id, $ext !== '' ? $ext : 'bin', 'chat');
        try {
            MediaStorage::putLocalFile($path, $file->getRealPath(), $mime);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The file could not be saved. Try again in a moment.'), 500);
        }

        $media = MeetMedia::create([
            'usersId' => $owner->id,
            'kind' => 'file',
            'source' => 'chat',
            'name' => $name,
            'path' => $path,
            'mime' => mb_substr($mime, 0, 100),
            'sizeBytes' => $size,
            'status' => 'ready',
            'meta' => ['roomId' => $room->id, 'peerId' => $p->peerId, 'by' => $p->name],
            'delete_status' => 'active',
        ]);
        $message = MeetMessage::create([
            'roomId' => $room->id,
            'participantId' => $p->id,
            'peerId' => $p->peerId,
            'name' => $p->name,
            'body' => $name,
            'kind' => 'file',
            'mediaId' => $media->id,
            'uid' => $uid !== '' ? $uid : null,
            'delete_status' => 'active',
        ]);
        $message->setRelation('media', $media);

        return $this->ok(['message' => $message->toClient()]);
    }

    /** A shared file through its signed link: a download, with nosniff (never a page in the browser). */
    public function download(Request $request, int $id, string $name): Response
    {
        $media = MeetMedia::active()->where('id', $id)->where('source', 'chat')->where('status', 'ready')->first();
        abort_unless($media && $media->path, 404);
        $mime = in_array($media->mime, self::SAFE_MIMES, true) ? (string) $media->mime : 'application/octet-stream';

        $response = MediaStorage::serve($request, $media->path, $mime, (string) $media->name, 'private, max-age=3600');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    // ------------------------------------------------------------------

    /** A file name as it may be shown and saved: no folders, no control characters, at most 190 characters. */
    private static function fileName(string $original): string
    {
        $name = basename(str_replace('\\', '/', $original));
        $name = preg_replace('/[\x00-\x1F\x7F"<>|*?:]/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '', " .\t");
        if ($name === '') {
            $name = 'file';
        }
        if (mb_strlen($name) > 190) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 180).($ext !== '' ? '.'.mb_substr($ext, 0, 8) : '');
        }

        return $name;
    }

    /** An id the browser made (uid, g): letters, digits and _ - : . only, at most 40. */
    private static function token(mixed $value): string
    {
        return is_string($value) ? mb_substr(preg_replace('/[^A-Za-z0-9_\-:.]/', '', $value) ?? '', 0, 40) : '';
    }

    /**
     * [participant, room] for someone in the room (X-Meet-Peer + X-Meet-Secret), or [null, error response].
     * The same check as MeetApiController's calls.
     */
    private function peer(Request $request): array
    {
        $peerId = (string) $request->header('X-Meet-Peer', '');
        $secret = (string) $request->header('X-Meet-Secret', '');
        $p = ($peerId === '' || $secret === '' || strlen($peerId) > 36 || strlen($secret) > 200) ? null : MeetParticipant::where('peerId', $peerId)->first();
        if (! $p || ! $p->checkSecret($secret)) {
            return [null, $this->fail('Join the meeting first.', 401)];
        }
        $room = MeetRoom::whereKey($p->roomId)->first(self::ROOM_COLUMNS);
        if (! $room || $room->delete_status !== 'active') {
            return [null, $this->fail('This meeting was removed.', 410)];
        }
        if ($p->status !== 'in') {
            return [null, $this->fail($p->status === 'waiting' ? 'Wait until the host lets you in.' : 'You are not in the meeting any more.', 403)];
        }

        return [$p, $room];
    }
}

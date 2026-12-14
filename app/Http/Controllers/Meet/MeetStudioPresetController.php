<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetStudioPreset;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetScenes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Studio's presets (the room's owner, signed in): a whole Studio setup
 * (every scene with its own look) saved from one room to load into any of
 * the account's rooms.
 *
 *   index    GET    /meet/studio-presets          the account's presets, newest first
 *   store    POST   /meet/studio-presets          {name, preset} → the new preset (the same name: replaced)
 *   destroy  DELETE /meet/studio-presets/{id}
 *
 * Answers use the room page's envelope ({success, message, data}). Another
 * account's preset is "not found".
 */
class MeetStudioPresetController extends Controller
{
    use JsonEnvelope;

    public function index(Request $request): JsonResponse
    {
        $rows = MeetStudioPreset::forUser($request->user()->id)->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(MeetStudioPreset::MAX_PER_ACCOUNT)->get();

        return $this->ok($rows->map->toClient()->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $name = MeetRooms::clean($request->input('name'), 80);
        if ($name === '') {
            return $this->fail('Give the preset a name.');
        }
        $preset = $this->preset($request);
        if (isset($preset['error'])) {
            return $this->fail($preset['error'], $preset['status']);
        }
        $same = MeetStudioPreset::forUser($user->id)->where('name', $name)->first();
        if ($same) {
            $same->forceFill(['preset' => $preset['json']])->save();

            return $this->ok($same->toClient(), 'Preset updated.');
        }
        if (MeetStudioPreset::forUser($user->id)->count() >= MeetStudioPreset::MAX_PER_ACCOUNT) {
            return $this->fail('You can keep '.MeetStudioPreset::MAX_PER_ACCOUNT.' presets. Delete one you no longer use first.', 409);
        }
        $row = MeetStudioPreset::create([
            'usersId' => $user->id,
            'name' => $name,
            'preset' => $preset['json'],
        ]);

        return $this->ok($row->toClient(), 'Preset saved.');
    }

    public function destroy(Request $request, int $preset): JsonResponse
    {
        $row = MeetStudioPreset::forUser($request->user()->id)->whereKey($preset)->first();
        if (! $row) {
            return $this->fail('That preset was not found.', 404);
        }
        $row->delete();

        return $this->ok(['id' => $preset], 'Preset deleted.');
    }

    /**
     * The request's preset as checked JSON, or why it can't be saved (413 when too big).
     *
     * @return array{json?: string, error?: string, status?: int}
     */
    private function preset(Request $request): array
    {
        $preset = null;
        if ($request->isJson()) {
            $raw = json_decode((string) $request->getContent(), false, 64);
            $preset = is_object($raw) && property_exists($raw, 'preset') ? $raw->preset : null;
        } else {
            $preset = $request->input('preset');
            if (is_string($preset)) {
                $preset = json_decode($preset, false, 64);
            }
        }
        $error = MeetScenes::presetError($preset);
        if ($error !== null) {
            return ['error' => $error, 'status' => MeetScenes::isTooBig($error) ? 413 : 422];
        }

        return ['json' => (string) json_encode($preset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
}

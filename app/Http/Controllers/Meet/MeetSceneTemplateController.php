<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetSceneTemplate;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetScenes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Studio's scene templates (the room's owner, signed in): a scene saved
 * from one room to reuse in any of the account's rooms.
 *
 *   index    GET    /meet/scene-templates          the account's templates, newest first
 *   store    POST   /meet/scene-templates          {name, scene} → the new template
 *   update   PUT    /meet/scene-templates/{id}     {name?, scene?}
 *   destroy  DELETE /meet/scene-templates/{id}
 *
 * Answers use the room page's envelope ({success, message, data}). Another
 * account's template is "not found".
 */
class MeetSceneTemplateController extends Controller
{
    use JsonEnvelope;

    public function index(Request $request): JsonResponse
    {
        $rows = MeetSceneTemplate::forUser($request->user()->id)->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(MeetSceneTemplate::MAX_PER_ACCOUNT)->get();

        return $this->ok($rows->map->toClient()->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $name = MeetRooms::clean($request->input('name'), 80);
        if ($name === '') {
            return $this->fail('Give the template a name.');
        }
        $scene = $this->scene($request);
        if (isset($scene['error'])) {
            return $this->fail($scene['error'], $scene['status']);
        }
        if (MeetSceneTemplate::forUser($user->id)->count() >= MeetSceneTemplate::MAX_PER_ACCOUNT) {
            return $this->fail('You can keep '.MeetSceneTemplate::MAX_PER_ACCOUNT.' templates. Delete one you no longer use first.', 409);
        }
        $template = MeetSceneTemplate::create([
            'usersId' => $user->id,
            'name' => $name,
            'scene' => $scene['json'],
        ]);

        return $this->ok($template->toClient(), 'Template saved.');
    }

    public function update(Request $request, int $template): JsonResponse
    {
        $row = $this->own($request, $template);
        if (! $row) {
            return $this->fail('That template was not found.', 404);
        }
        $fields = [];
        if ($request->has('name')) {
            $name = MeetRooms::clean($request->input('name'), 80);
            if ($name === '') {
                return $this->fail('Give the template a name.');
            }
            $fields['name'] = $name;
        }
        if ($request->has('scene')) {
            $scene = $this->scene($request);
            if (isset($scene['error'])) {
                return $this->fail($scene['error'], $scene['status']);
            }
            $fields['scene'] = $scene['json'];
        }
        if ($fields) {
            $row->forceFill($fields)->save();
        }

        return $this->ok($row->toClient(), 'Template saved.');
    }

    public function destroy(Request $request, int $template): JsonResponse
    {
        $row = $this->own($request, $template);
        if (! $row) {
            return $this->fail('That template was not found.', 404);
        }
        $row->delete();

        return $this->ok(['id' => $template], 'Template deleted.');
    }

    // ------------------------------------------------------------------

    private function own(Request $request, int $id): ?MeetSceneTemplate
    {
        return MeetSceneTemplate::forUser($request->user()->id)->whereKey($id)->first();
    }

    /**
     * The request's scene as checked JSON, or why it can't be saved (413 when too big).
     *
     * @return array{json?: string, error?: string, status?: int}
     */
    private function scene(Request $request): array
    {
        $scene = null;
        if ($request->isJson()) {
            $raw = json_decode((string) $request->getContent(), false, 64);
            $scene = is_object($raw) && property_exists($raw, 'scene') ? $raw->scene : null;
        } else {
            $scene = $request->input('scene');
            if (is_string($scene)) {
                $scene = json_decode($scene, false, 64);
            }
        }
        $error = MeetScenes::templateError($scene);
        if ($error !== null) {
            return ['error' => $error, 'status' => MeetScenes::isTooBig($error) ? 413 : 422];
        }

        return ['json' => (string) json_encode($scene, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
}

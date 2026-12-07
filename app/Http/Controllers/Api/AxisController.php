<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AxisEvent;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Meet\LiveKit;
use App\Services\Mother\MotherClient;
use App\Services\Usage\UsageMeter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * DS AXIS → Meetly (signed; see VerifyAxisSignature):
 *
 *   POST /api/axis/v1/events        payment.updated | client.plan | client.status | client.hours
 *   GET  /api/axis/v1/health        is the link alive, a few counts
 *   GET  /api/axis/v1/clients/{ref} one account's plan, usage and recent meetings
 *
 * Events are idempotent by id: a redelivered event answers ok without doing it again.
 */
class AxisController extends Controller
{
    public function __construct(private Subscriptions $subscriptions, private UsageMeter $usage) {}

    public function events(Request $request): JsonResponse
    {
        $id = (string) $request->input('id', '');
        $type = (string) $request->input('type', '');
        $data = (array) $request->input('data', []);

        if ($id === '' || mb_strlen($id) > 64 || $type === '') {
            return response()->json(['ok' => false, 'message' => 'An event needs an id and a type.'], 422);
        }
        if (AxisEvent::whereKey($id)->exists()) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $ref = (string) ($data['ref'] ?? '');
        $user = $ref !== '' ? User::findByAxisRef($ref) : null;
        $known = ['payment.updated', 'client.plan', 'client.status', 'client.hours'];

        if (in_array($type, $known, true) && ! $user) {
            return response()->json(['ok' => false, 'message' => 'No Meetly account has the ref "'.$ref.'".'], 404);
        }

        try {
            DB::transaction(function () use ($id, $type, $data, $user, $known) {
                AxisEvent::create(['id' => $id, 'type' => $type, 'data' => $data]);

                if (! in_array($type, $known, true)) {
                    return;
                }

                match ($type) {
                    'payment.updated' => empty($data['token']) ? null : $this->subscriptions->sync($user, $data),
                    'client.plan' => $this->subscriptions->setPlan($user, (string) ($data['plan'] ?? 'free'), $data['endsAt'] ?? null, $data['reason'] ?? null),
                    'client.status' => $this->subscriptions->setStatus($user, (string) ($data['status'] ?? 'active'), $data['reason'] ?? null),
                    'client.hours' => $this->subscriptions->grantHours($user, (int) ($data['hours'] ?? 0), (int) ($data['validDays'] ?? 90), $data['reason'] ?? null),
                };
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        return response()->json(in_array($type, $known, true) ? ['ok' => true] : ['ok' => true, 'ignored' => true]);
    }

    public function health(LiveKit $liveKit, MotherClient $mother): JsonResponse
    {
        return response()->json(['data' => [
            'app' => 'meetly',
            'version' => (string) config('app.version', '1.0'),
            'time' => now()->toIso8601String(),
            'users' => User::count(),
            'payingUsers' => User::query()->where('plan', '!=', 'free')->where('plan_ends_at', '>', now())->count(),
            'livekit' => $liveKit->configured(),
            'mother' => $mother->configured(),
        ]]);
    }

    public function client(string $ref): JsonResponse
    {
        $user = User::findByAxisRef($ref);
        if (! $user) {
            return response()->json(['message' => 'No Meetly account has that ref.'], 404);
        }

        $summary = $this->usage->summary($user);
        $meetings = MeetSession::query()
            ->with('room:id,title')
            ->where('usersId', $user->id)
            ->latest('startedAt')
            ->limit(10)
            ->get()
            ->map(fn (MeetSession $s) => [
                'title' => $s->room?->title ?? 'Meeting',
                'startedAt' => $s->startedAt?->toIso8601String(),
                'minutes' => $s->minutes(),
                'peak' => $s->peakPeople,
                'engine' => $s->engine,
            ]);

        return response()->json(['data' => [
            'ref' => $user->axisRef(),
            'name' => $user->name,
            'email' => $user->email,
            'plan' => $user->planKey(),
            'planEndsAt' => $user->planEndsAt()?->toIso8601String(),
            'status' => $user->status,
            'createdAt' => $user->created_at?->toIso8601String(),
            'lastSeenAt' => $user->last_seen_at?->toIso8601String(),
            'usage' => [
                'periodStart' => $summary['periodStart']->toIso8601String(),
                'periodEnd' => $summary['periodEnd']->toIso8601String(),
                'largeRoomMinutes' => $summary['largeRoom']['used'],
                'largeRoomCapMinutes' => $summary['largeRoom']['cap'],
                'extraMinutes' => $summary['largeRoom']['creditLeft'],
                'storageBytes' => $summary['storage']['used'],
                'storageCapBytes' => $summary['storage']['cap'],
                'transcriptionMinutes' => $summary['transcription']['used'],
                'transcriptionCapMinutes' => $summary['transcription']['cap'],
            ],
            'meetings' => $meetings,
            'recordings' => $user->recordings()->where('delete_status', 'active')->count(),
        ]]);
    }
}

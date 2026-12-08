<?php

namespace App\Services\Meet;

use App\Jobs\SendMeetWebhook;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Support\PaidFeatures;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * A meeting's webhook (paid plans): Meetly POSTs JSON to the host's URL when
 * someone registers (registration.created) or comes into the room
 * (participant.joined), so they can pass people on to a CRM, a sheet or an
 * automation tool. Sent right after the response (deferred: never slows the guest down),
 * once, with a 6-second timeout; the last delivery is kept on the room
 * (webhookLog) for the host to see.
 *
 * Every request is signed: X-Meetly-Signature = "sha256=" + HMAC-SHA256 of
 * "{X-Meetly-Timestamp}.{raw body}" with the meeting's webhook secret. The
 * URL must be public https (App\Support\PublicUrl); the request goes to the
 * address that was checked and never follows redirects.
 */
class MeetWebhooks
{
    public const EVENTS = ['registration.created', 'participant.joined', 'booking.created', 'booking.cancelled', 'test'];

    /** Someone came into the room (not the owner): queued for after the response. */
    public static function joined(MeetRoom $room, MeetParticipant $participant): void
    {
        if ($participant->role === 'host' || ! self::active($room)) {
            return;
        }
        $registration = $participant->registrationId ? MeetRegistration::find($participant->registrationId) : null;
        self::later((int) $room->id, 'participant.joined', [
            'participant' => [
                'id' => $participant->peerId,
                'name' => $participant->name,
                'headline' => $participant->headline,
                'role' => $participant->role,
                'joinedAt' => ($participant->joinedAt ?? now())->toIso8601String(),
            ],
            'registration' => $registration ? self::registration($registration) : null,
        ]);
    }

    /** Someone filled in the join form (or booked a time). */
    public static function registered(MeetRoom $room, MeetRegistration $registration, array $extra = []): void
    {
        if (! self::active($room)) {
            return;
        }
        self::later((int) $room->id, 'registration.created', ['registration' => self::registration($registration)] + $extra);
    }

    /** Queue any event (booking pages use booking.created / booking.cancelled). */
    public static function send(MeetRoom $room, string $event, array $data): void
    {
        if (self::active($room) && in_array($event, self::EVENTS, true)) {
            self::later((int) $room->id, $event, $data);
        }
    }

    /** Runs the delivery after the response (deferred: no queue worker needed, and never twice). */
    private static function later(int $roomId, string $event, array $data): void
    {
        defer(fn () => (new SendMeetWebhook($roomId, $event, $data))->handle());
    }

    /** The room has a webhook and its owner's plan includes webhooks. */
    public static function active(MeetRoom $room): bool
    {
        return (string) $room->webhookUrl !== '' && (string) $room->webhookSecret !== ''
            && PaidFeatures::allows(MeetRooms::owner($room), 'webhooks');
    }

    /**
     * POSTs one event now and notes how it went on the room.
     *
     * @return array{ok: bool, status: ?int, error: ?string}
     */
    public static function deliver(MeetRoom $room, string $event, array $data): array
    {
        $url = (string) $room->webhookUrl;
        $secret = (string) $room->webhookSecret;
        $result = ['ok' => false, 'status' => null, 'error' => null];

        $target = PublicUrl::check($url);
        if (! $target['ok'] || $secret === '') {
            $result['error'] = $target['error'] ?? 'The webhook has no secret yet. Save it again.';
        } else {
            $body = json_encode([
                'id' => (string) Str::uuid(),
                'event' => $event,
                'occurredAt' => now()->utc()->toIso8601String(),
                'meeting' => self::meeting($room),
            ] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $timestamp = (string) time();
            $ip = str_contains((string) $target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            try {
                $response = Http::timeout(6)->connectTimeout(4)->withoutRedirecting()
                    ->withOptions(['curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$ip]]])
                    ->withHeaders([
                        'User-Agent' => 'Meetly-Webhooks/1.0',
                        'X-Meetly-Event' => $event,
                        'X-Meetly-Timestamp' => $timestamp,
                        'X-Meetly-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret),
                    ])
                    ->withBody((string) $body, 'application/json')
                    ->post($url);
                $result['status'] = $response->status();
                $result['ok'] = $response->successful();
                if (! $result['ok']) {
                    $result['error'] = 'Your server answered '.$response->status().'.';
                }
            } catch (Throwable $e) {
                $result['error'] = 'We couldn’t reach your server ('.Str::limit($e->getMessage(), 120).').';
            }
        }

        MeetRoom::whereKey($room->id)->update(['webhookLog' => json_encode([
            'at' => now()->toIso8601String(),
            'event' => $event,
            'ok' => $result['ok'],
            'status' => $result['status'],
            'error' => $result['error'],
        ])]);

        return $result;
    }

    /** The meeting part of every event. */
    public static function meeting(MeetRoom $room): array
    {
        return [
            'code' => $room->code,
            'title' => $room->title,
            'mode' => (string) ($room->mode ?: 'meeting'),
            'url' => $room->joinUrl(),
            'scheduledAt' => $room->scheduledAt?->copy()->utc()->toIso8601String(),
            'durationMinutes' => $room->durationMinutes,
        ];
    }

    public static function registration(MeetRegistration $registration): array
    {
        return [
            'id' => $registration->id,
            'name' => $registration->name,
            'email' => $registration->email,
            'phone' => $registration->phone,
            'answers' => (object) $registration->answerList(),
            'timezone' => $registration->timezone,
            'source' => $registration->source,
            'registeredAt' => $registration->created_at?->copy()->utc()->toIso8601String(),
        ];
    }
}

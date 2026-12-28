<?php

namespace App\Services\Crm;

use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Someone signed in to LemonJuice who opens another host's meeting: the room page hands their browser a pass
 * (only when the room keeps contacts, and the join screen says so), and joining with it puts their account's
 * name and e-mail in the host's contacts (CrmTracker::contactFor). The pass is for one room, lasts a while, and
 * can't stand for the owner (the owner joins with a host ticket).
 */
final class GuestPass
{
    public const HOURS = 12;

    public static function for(MeetRoom $room, User $user): string
    {
        return Crypt::encryptString(json_encode([
            'r' => (int) $room->id,
            'u' => (int) $user->id,
            'k' => 'guest',
            'exp' => now()->getTimestamp() + 3600 * self::HOURS,
        ]));
    }

    /** The account a pass stands for, or null (none, another room's, the owner's, expired, unreadable). */
    public static function user(mixed $pass, MeetRoom $room): ?User
    {
        if (! is_string($pass) || $pass === '' || strlen($pass) > 2000) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($pass), true);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($data) || ($data['k'] ?? null) !== 'guest' || (int) ($data['r'] ?? 0) !== (int) $room->id
            || (int) ($data['exp'] ?? 0) < now()->getTimestamp() || (int) ($data['u'] ?? 0) === (int) $room->usersId) {
            return null;
        }

        return User::find((int) $data['u']);
    }

    /** The pass a signed-in visitor's room page gets (null: the owner, nobody signed in, or the room keeps no contacts). */
    public static function forPage(MeetRoom $room, ?User $user): ?string
    {
        if (! $user || (int) $user->id === (int) $room->usersId || ! Crm::settings($room)['on']) {
            return null;
        }

        return self::for($room, $user);
    }
}

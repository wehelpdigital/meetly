<?php

namespace App\Services\Account;

use App\Jobs\SyncClientToAxis;
use App\Models\Deck;
use App\Models\LiveStream;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use App\Services\Crm\Crm;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Deleting an account (by its owner in Settings, or by an admin): library
 * files are removed, rooms and recordings marked deleted, everything kept for
 * live streaming (keys, tokens, the licence code) deleted, the contacts (CRM:
 * people, what they did, tags, fields) deleted, the profile is
 * anonymised (the row stays for payments and the audit log), every session
 * is ended and DS AXIS hears about it.
 */
class AccountDeletion
{
    public function delete(User $user, string $reason): void
    {
        MeetMedia::query()->where('usersId', $user->id)->get()->each(function (MeetMedia $media) {
            MediaStorage::delete($media->path);
            MediaStorage::delete($media->thumbPath);
        });
        MeetMedia::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        MeetRecording::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        MeetRoom::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        Deck::query()->where('user_id', $user->id)->delete();
        Crm::forgetAccount((int) $user->id);
        foreach ([LiveStream::class, StreamDestination::class, StreamApp::class, StreamLicense::class] as $streaming) {
            $streaming::query()->where('user_id', $user->id)->delete();
        }
        MediaStorage::delete($user->avatar_path);

        $user->forceFill([
            'name' => 'Deleted account',
            'email' => 'deleted+'.$user->id.'@meetly.invalid',
            'phone' => null,
            'avatar_path' => null,
            'brand' => null,
            'status' => 'suspended',
            'status_reason' => mb_substr($reason, 0, 250),
            'is_admin' => false,
            'password' => Hash::make(bin2hex(random_bytes(16))),
            'remember_token' => null,
        ])->save();

        self::endSessions($user);
        SyncClientToAxis::dispatch($user->id);
    }

    /** Signs the account out everywhere (database sessions; a rotated remember token ends "remember me"). */
    public static function endSessions(User $user, ?string $keepSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($keepSessionId, fn ($query) => $query->where('id', '!=', $keepSessionId))
            ->delete();
    }
}

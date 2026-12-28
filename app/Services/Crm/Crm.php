<?php

namespace App\Services\Crm;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetJoinForms;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * The host's contacts (CRM): who is saved, with which tags and fields.
 *
 * Every meeting, webinar (pre-recorded ones too) and booking page has CRM settings (meet_rooms.crm,
 * booking_pages.crm), set in its "Contacts" set-up step:
 *
 *   on       save the people who register, book or come in (with an e-mail) as contacts
 *   tagRoom  tag them with the meeting's name (a booking page: the page's title)
 *   tags     more of the account's tags to put on them (crm_tags ids)
 *   fields   keep their join-form answers as contact fields
 *   map      question id => the contact field key it is kept as ('' = not kept); a question not in the map is
 *            kept in a field of its own name (made when first needed: CrmFields)
 *
 * A room made by a booking follows its booking page's settings. Nothing is set: everything on.
 *
 * People are found again by e-mail: remember() merges into the account's contact with that e-mail, fills what
 * it lacks and never wipes anything. Someone with no e-mail is not saved. What happens in a meeting is kept as
 * activities by CrmTracker; both run after the response where they can (later()), and a failure is reported,
 * never passed on to the guest.
 */
final class Crm
{
    public const DEFAULTS = ['on' => true, 'tagRoom' => true, 'tags' => [], 'fields' => true, 'map' => []];

    /** A meeting can put at most this many extra tags on its people. */
    public const MAX_ROOM_TAGS = 20;

    /**
     * The room's settings with every key filled in (a booked meeting: its booking page's).
     *
     * @return array{on: bool, tagRoom: bool, tags: list<int>, fields: bool, map: array<string, string>}
     */
    public static function settings(MeetRoom $room): array
    {
        if ($room->bookingId) {
            $page = Booking::find($room->bookingId)?->page;
            if ($page) {
                return self::pageSettings($page);
            }
        }

        return self::clean(is_array($room->crm) ? $room->crm : []);
    }

    /**
     * A booking page's settings with every key filled in.
     *
     * @return array{on: bool, tagRoom: bool, tags: list<int>, fields: bool, map: array<string, string>}
     */
    public static function pageSettings(BookingPage $page): array
    {
        return self::clean(is_array($page->crm) ? $page->crm : []);
    }

    /**
     * Stored settings, every key filled in and of the right type.
     *
     * @param  array<string, mixed>  $crm
     * @return array{on: bool, tagRoom: bool, tags: list<int>, fields: bool, map: array<string, string>}
     */
    public static function clean(array $crm): array
    {
        $map = [];
        foreach ((array) ($crm['map'] ?? []) as $question => $key) {
            if (is_string($question) && $question !== '' && (is_string($key) || $key === null)) {
                $map[mb_substr($question, 0, 40)] = mb_substr((string) $key, 0, 60);
            }
        }

        return [
            'on' => (bool) ($crm['on'] ?? self::DEFAULTS['on']),
            'tagRoom' => (bool) ($crm['tagRoom'] ?? self::DEFAULTS['tagRoom']),
            'tags' => array_values(array_unique(array_map('intval', array_filter((array) ($crm['tags'] ?? []), 'is_numeric')))),
            'fields' => (bool) ($crm['fields'] ?? self::DEFAULTS['fields']),
            'map' => $map,
        ];
    }

    /**
     * Settings from the step's form, for the account: its tags picked (ids it owns) and new ones made by name.
     *
     * @param  array<string, mixed>  $input  on, tagRoom, tags[], newTags[], fields, map[question id]
     * @return array{on: bool, tagRoom: bool, tags: list<int>, fields: bool, map: array<string, string>}
     */
    public static function fromForm(array $input, User $owner): array
    {
        $ids = array_map('intval', array_filter((array) ($input['tags'] ?? []), 'is_numeric'));
        $tags = CrmTag::where('user_id', $owner->id)->whereIn('id', $ids)->pluck('id')->all();
        foreach ((array) ($input['newTags'] ?? []) as $name) {
            $tag = is_string($name) ? self::tag($owner->id, $name) : null;
            if ($tag) {
                $tags[] = (int) $tag->id;
            }
        }
        $keys = CrmFields::keys($owner->id);
        $map = [];
        foreach ((array) ($input['map'] ?? []) as $question => $key) {
            $key = (string) $key;
            if (is_string($question) && ($key === '' || $key === CrmFields::AUTO || in_array($key, $keys, true))) {
                if ($key !== CrmFields::AUTO) {
                    $map[$question] = $key;
                }
            }
        }

        return self::clean([
            'on' => filter_var($input['on'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tagRoom' => filter_var($input['tagRoom'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tags' => array_slice(array_values(array_unique($tags)), 0, self::MAX_ROOM_TAGS),
            'fields' => filter_var($input['fields'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'map' => $map,
        ]);
    }

    /** The account's tag of that name (made, in a colour of its own, when it has none yet; null: no name, or too many tags). */
    public static function tag(int $ownerId, string $name): ?CrmTag
    {
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? '');
        $name = mb_substr($name, 0, CrmTag::MAX_NAME);
        if ($name === '') {
            return null;
        }
        $tag = CrmTag::where('user_id', $ownerId)->where('name', $name)->first();
        if ($tag) {
            return $tag;
        }
        if (CrmTag::where('user_id', $ownerId)->count() >= CrmTag::MAX_PER_ACCOUNT) {
            return null;
        }
        $colors = array_keys(CrmTag::COLORS);
        try {
            return CrmTag::create(['user_id' => $ownerId, 'name' => $name, 'color' => $colors[crc32(mb_strtolower($name)) % count($colors)]]);
        } catch (QueryException) {
            return CrmTag::where('user_id', $ownerId)->where('name', $name)->first(); // made at the same moment
        }
    }

    /**
     * The account's contact with this e-mail, made or brought up to date: a name or phone it lacks is filled in,
     * first and last seen move out to include $at. Null when the e-mail isn't one.
     *
     * @param  array{email: ?string, name?: ?string, phone?: ?string}  $person
     */
    public static function remember(int $ownerId, array $person, string $source, ?CarbonInterface $at = null): ?CrmContact
    {
        $email = mb_strtolower(trim((string) ($person['email'] ?? '')));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $at ??= now();
        $name = mb_substr(trim((string) ($person['name'] ?? '')), 0, 120) ?: null;
        $phone = mb_substr(trim((string) ($person['phone'] ?? '')), 0, 40) ?: null;

        $contact = CrmContact::where('user_id', $ownerId)->where('email', $email)->first();
        if (! $contact) {
            try {
                return CrmContact::create([
                    'user_id' => $ownerId, 'email' => $email, 'name' => $name, 'phone' => $phone,
                    'source' => array_key_exists($source, CrmContact::SOURCES) ? $source : 'manual',
                    'first_seen_at' => $at, 'last_seen_at' => $at,
                ]);
            } catch (QueryException) {
                $contact = CrmContact::where('user_id', $ownerId)->where('email', $email)->first(); // saved at the same moment
                if (! $contact) {
                    return null;
                }
            }
        }
        $changes = [];
        if ($name && trim((string) $contact->name) === '') {
            $changes['name'] = $name;
        }
        if ($phone && trim((string) $contact->phone) === '') {
            $changes['phone'] = $phone;
        }
        if (! $contact->first_seen_at || $at->lt($contact->first_seen_at)) {
            $changes['first_seen_at'] = $at;
        }
        if (! $contact->last_seen_at || $at->gt($contact->last_seen_at)) {
            $changes['last_seen_at'] = $at;
        }
        if ($changes) {
            $contact->forceFill($changes)->save();
        }

        return $contact;
    }

    /** Puts tags on a contact (already there: left as they are); $auto: by a meeting's settings ($roomId: which). */
    public static function addTags(CrmContact $contact, array $tagIds, bool $auto = false, ?int $roomId = null): void
    {
        $tagIds = array_values(array_unique(array_map('intval', $tagIds)));
        if ($tagIds === []) {
            return;
        }
        $have = $contact->tags()->pluck('crm_tags.id')->map(fn ($id) => (int) $id)->all();
        $new = array_diff(CrmTag::where('user_id', $contact->user_id)->whereIn('id', $tagIds)->pluck('id')->map(fn ($id) => (int) $id)->all(), $have);
        if ($new === []) {
            return;
        }
        $contact->tags()->attach(array_fill_keys($new, ['auto' => $auto, 'room_id' => $roomId, 'created_at' => now()]));
    }

    /**
     * The tags a meeting's (or booking page's) settings put on its people: its own name's, then the picked ones.
     *
     * @param  array{tagRoom: bool, tags: list<int>}  $settings
     * @return list<int>
     */
    public static function tagIds(int $ownerId, array $settings, string $name): array
    {
        $ids = $settings['tags'];
        if ($settings['tagRoom'] && ($tag = self::tag($ownerId, $name))) {
            array_unshift($ids, (int) $tag->id);
        }

        return array_values(array_unique($ids));
    }

    /** The tag a meeting's people get by its settings: its title (a booked meeting: its booking page's). */
    public static function tagName(MeetRoom $room): string
    {
        $page = $room->bookingId ? Booking::find($room->bookingId)?->page : null;

        return (string) ($page ? $page->title : $room->title);
    }

    /**
     * Someone filled in a meeting's or webinar's join form: their contact (made or merged), its tags and fields,
     * and the "registered" activity. Null when the room keeps no contacts. $onlyBlanks: answers fill in only
     * empty fields (crm:backfill).
     */
    public static function registered(MeetRoom $room, MeetRegistration $registration, bool $onlyBlanks = false): ?CrmContact
    {
        $settings = self::settings($room);
        if (! $settings['on'] || $registration->isCancelled()) {
            return null;
        }
        $at = $registration->created_at ?? now();
        $page = $room->bookingId ? Booking::find($room->bookingId)?->page : null;
        $source = $page ? 'booking' : ($room->isWebinar() ? 'webinar' : 'form');
        $contact = self::remember((int) $room->usersId, $registration->only(['email', 'name', 'phone']), $source, $at);
        if (! $contact) {
            return null;
        }
        self::addTags($contact, self::tagIds((int) $room->usersId, $settings, self::tagName($room)), true, (int) $room->id);
        if ($settings['fields']) {
            $questions = $page ? $page->form()['fields'] : MeetJoinForms::config($room)['fields'];
            CrmFields::keep($contact, $questions, (array) $registration->answers, $settings['map'], $onlyBlanks);
        }
        if (! $page) { // a booking is kept as "booked" (booked())
            CrmTracker::record($contact, 'registered', $at, [
                'room_id' => $room->id,
                'data' => ['source' => (string) $registration->source, 'registration_id' => (int) $registration->id, 'title' => (string) $room->title],
                'ref' => 'reg:'.$registration->id,
            ]);
        }

        return $contact;
    }

    /**
     * Someone booked a time on a booking page: their contact, its tags and fields, and the "booked" activity.
     * $onlyBlanks: answers fill in only empty fields (crm:backfill).
     */
    public static function booked(BookingPage $page, Booking $booking, MeetRegistration $registration, bool $onlyBlanks = false): ?CrmContact
    {
        $settings = self::pageSettings($page);
        if (! $settings['on']) {
            return null;
        }
        $at = $booking->created_at ?? now();
        $contact = self::remember((int) $page->usersId, ['email' => $booking->email, 'name' => $booking->name, 'phone' => $registration->phone], 'booking', $at);
        if (! $contact) {
            return null;
        }
        self::addTags($contact, self::tagIds((int) $page->usersId, $settings, (string) $page->title), true, (int) $booking->roomId);
        if ($settings['fields']) {
            CrmFields::keep($contact, $page->form()['fields'], (array) $registration->answers, $settings['map'], $onlyBlanks);
        }
        CrmTracker::record($contact, 'booked', $at, [
            'room_id' => $booking->roomId,
            'data' => [
                'booking_id' => (int) $booking->id, 'page_id' => (int) $page->id, 'title' => (string) $page->title,
                'starts_at' => $booking->startsAt?->toIso8601String(), 'notes' => $booking->notes ? mb_substr((string) $booking->notes, 0, 300) : null,
            ],
            'ref' => 'booking:'.$booking->id,
        ]);

        return $contact;
    }

    /** A booking was cancelled (by the booker or the host): the "booking_cancelled" activity of their contact. */
    public static function bookingCancelled(Booking $booking): void
    {
        $page = $booking->page;
        if (! $page || ! self::pageSettings($page)['on']) {
            return;
        }
        $contact = CrmContact::where('user_id', $booking->usersId)->where('email', mb_strtolower(trim((string) $booking->email)))->first();
        if ($contact) {
            CrmTracker::record($contact, 'booking_cancelled', $booking->cancelledAt ?? now(), [
                'room_id' => $booking->roomId,
                'data' => ['booking_id' => (int) $booking->id, 'by' => (string) $booking->cancelledBy, 'title' => (string) $page->title],
                'ref' => 'booking-cancel:'.$booking->id,
            ]);
        }
    }

    /** Deletes an account's contacts, what they did, its tags and its fields (the account is being deleted). */
    public static function forgetAccount(int $ownerId): void
    {
        $contacts = CrmContact::where('user_id', $ownerId)->pluck('id');
        foreach ($contacts->chunk(500) as $chunk) {
            DB::table('crm_contact_tag')->whereIn('contact_id', $chunk->all())->delete();
        }
        CrmActivity::where('user_id', $ownerId)->delete();
        CrmContact::where('user_id', $ownerId)->delete();
        CrmTag::where('user_id', $ownerId)->delete();
        CrmField::where('user_id', $ownerId)->delete();
    }

    /**
     * Runs CRM work where it can't hold a guest up or stop what they were doing: after the response (on the web),
     * at once elsewhere (commands, jobs, tests); a failure is reported and goes no further.
     */
    public static function later(Closure $work): void
    {
        $guarded = function () use ($work) {
            try {
                $work();
            } catch (Throwable $e) {
                report($e);
            }
        };
        if (app()->runningInConsole()) {
            $guarded();

            return;
        }
        defer($guarded);
    }

    /** A short, stable reference for a moment (activity refs). */
    public static function stamp(?CarbonInterface $at): string
    {
        return (string) ($at?->getTimestamp() ?? 0);
    }

    /** A field key made from a label: lower case, underscores ("What do you sell?" → what_do_you_sell). */
    public static function keyFor(string $label): string
    {
        return mb_substr(Str::slug(Str::ascii($label), '_'), 0, 50) ?: 'field';
    }
}

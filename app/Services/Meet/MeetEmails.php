<?php

namespace App\Services\Meet;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Support\EmailMarkup;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailables\Content;

/**
 * The e-mails a meeting's registrants get, in the host's own words
 * (meet_rooms.emails):
 *
 *   confirmation  {subject, body}            right after they register (a meeting with a date)
 *   reminders     [{minutes, subject, body}] one per reminder time (MeetJoinForms reminders.offsets)
 *   thanks        {on, hours, subject, body}  "Thanks for coming", hours after the meeting ended, to those who came
 *   missed        {on, hours, subject, body}  "Sorry we missed you", to those who registered but didn't come
 *
 * A null subject or body is Meetly's standard text: the confirmation and the
 * reminders then keep their usual design (emails.meet-registered,
 * emails.meet-reminder). Texts are written in EmailMarkup with merge fields
 * ({first_name}, {join_link}, {answer:<question id>}...) filled in per person.
 */
final class MeetEmails
{
    /** Which e-mail: kind => name. */
    public const KINDS = ['confirmation' => 'Confirmation', 'reminder' => 'Reminder', 'thanks' => 'Thanks for coming', 'missed' => 'Sorry we missed you'];

    /** When an after-the-meeting e-mail goes: hours after it ended => label. */
    public const AFTER_HOURS = [1 => '1 hour after', 2 => '2 hours after', 3 => '3 hours after', 6 => '6 hours after', 12 => '12 hours after', 24 => '1 day after', 48 => '2 days after', 72 => '3 days after'];

    public const MAX_SUBJECT = 200;

    public const MAX_BODY = 5000;

    /**
     * The room's e-mail settings, cleaned.
     *
     * @return array{confirmation: array{subject: ?string, body: ?string}, reminders: list<array{minutes: int, subject: ?string, body: ?string}>, thanks: array{on: bool, hours: int, subject: ?string, body: ?string}, missed: array{on: bool, hours: int, subject: ?string, body: ?string}}
     */
    public static function config(MeetRoom $room): array
    {
        return self::normalize((array) $room->emails, $room);
    }

    /**
     * Any input (the manage page, stored JSON) as clean settings. A text the
     * same as the standard one is kept as null (standard), so a later change
     * to the standard text reaches it. Reminder texts are kept for the room's
     * reminder times ($offsets, else the stored ones) only.
     *
     * @param  list<int>|null  $offsets
     * @return array{confirmation: array{subject: ?string, body: ?string}, reminders: list<array{minutes: int, subject: ?string, body: ?string}>, thanks: array{on: bool, hours: int, subject: ?string, body: ?string}, missed: array{on: bool, hours: int, subject: ?string, body: ?string}}
     */
    public static function normalize(array $input, MeetRoom $room, ?array $offsets = null): array
    {
        $out = ['confirmation' => self::texts((array) ($input['confirmation'] ?? []), self::defaults($room, 'confirmation')), 'reminders' => []];

        $offsets ??= MeetJoinForms::reminders($room)['offsets'];
        $reminderDefaults = self::defaults($room, 'reminder');
        foreach (array_filter((array) ($input['reminders'] ?? []), 'is_array') as $reminder) {
            $minutes = (int) ($reminder['minutes'] ?? 0);
            $texts = self::texts($reminder, $reminderDefaults);
            if (in_array($minutes, $offsets, true) && ($texts['subject'] !== null || $texts['body'] !== null) && ! in_array($minutes, array_column($out['reminders'], 'minutes'), true)) {
                $out['reminders'][] = ['minutes' => $minutes] + $texts;
            }
        }

        foreach (['thanks' => 24, 'missed' => 24] as $kind => $hours) {
            $after = (array) ($input[$kind] ?? []);
            $chosen = (int) ($after['hours'] ?? $hours);
            $out[$kind] = [
                'on' => filter_var($after['on'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'hours' => array_key_exists($chosen, self::AFTER_HOURS) ? $chosen : $hours,
            ] + self::texts($after, self::defaults($room, $kind));
        }

        return $out;
    }

    /**
     * Meetly's standard subject and body for an e-mail.
     *
     * @return array{subject: string, body: string}
     */
    public static function defaults(MeetRoom $room, string $kind): array
    {
        $what = $room->isWebinar() ? 'webinar' : 'meeting';

        return match ($kind) {
            'confirmation' => [
                'subject' => 'You’re registered: {title}',
                'body' => "# You’re registered\n\nHi {first_name},\n\nYou’re registered for **{title}**, hosted by {brand_name}.\n\n**{date} · {time}** ({timezone})\n\n[[Your join link]]({join_link})\n\nThis link is yours: it takes you straight in without the form.\nAdd it to your calendar: [Google Calendar]({google_calendar_link}) · [Apple / Outlook]({calendar_link})\n\nSee you there,\n{brand_name}",
            ],
            'reminder' => [
                'subject' => 'Reminder: {title} starts {starts_in}',
                'body' => "# {title} starts {starts_in}\n\nHi {first_name},\n\nThis is your reminder: **{title}**, hosted by {brand_name}, starts {starts_in}.\n\n**{date} · {time}** ({timezone})\n\n[[Join the {$what}]]({join_link})\n\nNo download needed: the link opens in your browser.\n\n{brand_name}",
            ],
            'thanks' => [
                'subject' => 'Thanks for coming to {title}',
                'body' => "Hi {first_name},\n\nThank you for joining **{title}**. It was great to have you there.\n\nWe hope it was useful, and we’d love to see you at the next one.\n\n{brand_name}",
            ],
            'missed' => [
                'subject' => 'Sorry we missed you at {title}',
                'body' => "Hi {first_name},\n\nWe missed you at **{title}**. No worries: life gets busy.\n\nKeep an eye on your inbox: we’ll let you know about the next one.\n\n{brand_name}",
            ],
            default => ['subject' => '{title}', 'body' => 'Hi {first_name},'],
        };
    }

    /**
     * The host's own subject and body for an e-mail, or null when it is the standard one.
     *
     * @return array{subject: ?string, body: ?string}|null
     */
    public static function custom(MeetRoom $room, string $kind, int $minutes = 0): ?array
    {
        $config = self::config($room);
        $texts = match ($kind) {
            'confirmation' => $config['confirmation'],
            'reminder' => collect($config['reminders'])->firstWhere('minutes', $minutes),
            'thanks', 'missed' => $config[$kind],
            default => null,
        };
        if (! $texts || ($texts['subject'] === null && $texts['body'] === null)) {
            return null;
        }

        return ['subject' => $texts['subject'], 'body' => $texts['body']];
    }

    /**
     * The subject and body to send: the host's own where they wrote one, else the standard.
     *
     * @return array{subject: string, body: string}
     */
    public static function template(MeetRoom $room, string $kind, int $minutes = 0): array
    {
        $defaults = self::defaults($room, $kind);
        $custom = self::custom($room, $kind, $minutes) ?? [];

        return ['subject' => $custom['subject'] ?? $defaults['subject'], 'body' => $custom['body'] ?? $defaults['body']];
    }

    /**
     * The after-the-meeting e-mails that are on: kind => hours after the end.
     *
     * @return array<string, int>
     */
    public static function followUps(MeetRoom $room): array
    {
        $config = self::config($room);
        $on = [];
        foreach (['thanks', 'missed'] as $kind) {
            if ($config[$kind]['on']) {
                $on[$kind] = $config[$kind]['hours'];
            }
        }

        return $on;
    }

    /**
     * Merge fields for the editor: {field} => what it is.
     *
     * @return array<string, string>
     */
    public static function fields(MeetRoom $room): array
    {
        $fields = [
            'first_name' => 'First name',
            'name' => 'Full name',
            'email' => 'E-mail',
            'phone' => 'Phone',
            'title' => ($room->isWebinar() ? 'Webinar' : 'Meeting').' name',
            'date' => 'Date',
            'time' => 'Time',
            'timezone' => 'Time zone',
            'starts_in' => 'Starts in',
            'repeats' => 'How it repeats',
            'join_link' => 'Their join link',
            'calendar_link' => 'Calendar file (.ics)',
            'google_calendar_link' => 'Google Calendar link',
            'host_name' => 'Your name',
            'brand_name' => 'Brand name',
        ];
        foreach (MeetJoinForms::questions(MeetJoinForms::config($room)['fields']) as $question) {
            $fields['answer:'.$question['id']] = 'Answer: '.$question['label'];
        }

        return $fields;
    }

    /**
     * What each merge field says for one registrant (the room's own link and Philippine time for the host).
     * Dates are in the registrant's time zone when their browser told us, else the room's.
     *
     * @return array<string, string>
     */
    public static function values(MeetRoom $room, ?MeetRegistration $registration, string $kind = 'confirmation', int $minutes = 0, ?CarbonInterface $start = null): array
    {
        $owner = MeetRooms::owner($room);
        $start ??= $room->scheduledAt;
        $zone = MeetTime::validZone($registration?->timezone) ?? MeetTime::HOME;
        $local = $start?->copy()->timezone($zone);
        $name = trim((string) ($registration?->name ?? $owner?->name ?? ''));
        $joinUrl = $registration?->token ? $registration->joinUrl() : $room->joinUrl();
        $length = (int) ($room->durationMinutes ?: 60);
        $repeats = MeetRepeats::labelFor($room);

        $values = [
            'first_name' => explode(' ', $name)[0] ?: 'there',
            'name' => $name,
            'email' => (string) ($registration?->email ?? $owner?->email ?? ''),
            'phone' => (string) ($registration?->phone ?? ''),
            'title' => (string) $room->title,
            'date' => $local ? $local->format('D, M j, Y') : '',
            'time' => $local ? $local->format('g:i A') : '',
            'timezone' => $local ? MeetTime::zoneName($zone) : '',
            'starts_in' => self::startsIn($kind, $minutes, $start),
            'repeats' => $repeats ? $repeats.' (Philippine time)' : '',
            'join_link' => $joinUrl,
            'calendar_link' => $start && $registration?->token ? route('room.registered.ics', ['code' => $room->code, 'token' => $registration->token]) : '',
            'google_calendar_link' => $start ? MeetTime::googleUrl((string) $room->title, $start, $length, 'Join: '.$joinUrl, $joinUrl, $repeats ? MeetRepeats::rrule(MeetRepeats::rule($room), $start) : null) : '',
            'host_name' => (string) ($owner?->name ?? ''),
            'brand_name' => (string) (($owner?->brandSettings()['name'] ?? null) ?: ($owner?->name ?? 'LemonJuice')),
        ];
        $answers = (array) ($registration?->answers ?? []);
        foreach (MeetJoinForms::questions(MeetJoinForms::config($room)['fields']) as $question) {
            $values['answer:'.$question['id']] = (string) ($answers[$question['id']]['value'] ?? '');
        }

        return $values;
    }

    /**
     * Made-up answers for a preview or a test e-mail: "Ana Santos", her link, the meeting's date (or tomorrow at 10).
     *
     * @return array<string, string>
     */
    public static function sampleValues(MeetRoom $room, string $kind, int $minutes = 0): array
    {
        $sample = new MeetRegistration([
            'name' => 'Ana Santos',
            'email' => 'ana@example.com',
            'phone' => '0917 123 4567',
            'timezone' => MeetTime::HOME,
        ]);
        $sample->forceFill(['token' => 'sample', 'roomId' => $room->id]);
        $sample->setRelation('room', $room);
        $answers = [];
        foreach (MeetJoinForms::questions(MeetJoinForms::config($room)['fields']) as $question) {
            $answers[$question['id']] = ['label' => $question['label'], 'value' => match ($question['type']) {
                'select', 'radio' => $question['options'][0] ?? 'A choice',
                'checkboxes' => implode(', ', array_slice($question['options'], 0, 2)),
                'checkbox' => 'Yes',
                'email' => 'ana@example.com',
                'phone' => '0917 123 4567',
                'number' => '12',
                'url' => 'https://example.com',
                'date' => now(MeetTime::HOME)->addWeek()->format('Y-m-d'),
                default => 'Ana’s answer',
            }];
        }
        $sample->answers = $answers;
        $start = $room->scheduledAt ?? now(MeetTime::HOME)->addDay()->setTime(10, 0);

        return self::values($room, $sample, $kind, $minutes ?: 60, $start);
    }

    /**
     * An e-mail filled in: its subject, HTML body and text body.
     *
     * @param  array{subject: string, body: string}  $template
     * @param  array<string, string>  $values
     * @return array{subject: string, html: string, text: string}
     */
    public static function render(MeetRoom $room, array $template, array $values): array
    {
        return [
            'subject' => EmailMarkup::line($template['subject'], $values, self::MAX_SUBJECT) ?: (string) $room->title,
            'html' => EmailMarkup::html($template['body'], $values),
            'text' => EmailMarkup::text($template['body'], $values),
        ];
    }

    /**
     * The mail content for a filled-in e-mail, in the host's brand.
     *
     * @param  array{subject: string, html: string, text: string}  $rendered
     */
    public static function content(MeetRoom $room, array $rendered): Content
    {
        return new Content(
            markdown: 'emails.meet-custom',
            text: 'emails.meet-custom-text',
            with: [
                'brand' => JoinBrand::for(MeetRooms::owner($room)),
                'bodyHtml' => $rendered['html'],
                'bodyText' => $rendered['text'],
            ],
        );
    }

    /** "in 1 hour", "tomorrow", "in 3 days": a reminder's own time, or how far off the start is now. */
    public static function startsIn(string $kind, int $minutes, ?CarbonInterface $start): string
    {
        if ($kind === 'reminder' && $minutes > 0) {
            return MeetJoinForms::soonLabel($minutes);
        }
        if (! $start || $start->lte(now())) {
            return in_array($kind, ['thanks', 'missed'], true) ? '' : 'soon';
        }
        $left = (int) ceil(now()->diffInMinutes($start, true));
        if ($left < 60) {
            return 'in '.$left.' '.($left === 1 ? 'minute' : 'minutes');
        }
        if ($left < 1440) {
            $hours = (int) round($left / 60);

            return 'in '.$hours.' '.($hours === 1 ? 'hour' : 'hours');
        }
        $days = (int) round($left / 1440);

        return $days === 1 ? 'tomorrow' : 'in '.$days.' days';
    }

    /**
     * A subject and body from the page: trimmed, line breaks made plain, and null when empty or the standard text.
     *
     * @param  array{subject: string, body: string}  $defaults
     * @return array{subject: ?string, body: ?string}
     */
    private static function texts(array $input, array $defaults): array
    {
        $subject = trim((string) preg_replace('/\s+/u', ' ', MeetRooms::clean($input['subject'] ?? '', self::MAX_SUBJECT)));
        $body = trim(mb_substr(str_replace(["\r\n", "\r"], "\n", is_scalar($input['body'] ?? null) ? (string) $input['body'] : ''), 0, self::MAX_BODY));
        $body = (string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body));
        $body = implode("\n", array_map('rtrim', explode("\n", $body)));

        return [
            'subject' => $subject === '' || $subject === $defaults['subject'] ? null : $subject,
            'body' => $body === '' || $body === $defaults['body'] ? null : $body,
        ];
    }
}

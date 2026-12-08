<?php

namespace App\Services\Meet;

use App\Models\MeetRoom;
use App\Support\PaidFeatures;
use Illuminate\Validation\Rule;

/**
 * A meeting's join form and reminders (paid plans).
 *
 * joinForm (meet_rooms.joinForm):
 *   enabled      guests fill it in before they come in
 *   intro        a line above the form
 *   phone        off | optional | required (name and e-mail are always asked)
 *   fields       up to 10 questions: {id, label, type: text|textarea|select|checkbox, required, options (select)}
 *   redirectUrl  a scheduled meeting only: where people go after registering (your thank-you page)
 *
 * A scheduled meeting's form is a registration: people sign up ahead, get a
 * personal link by e-mail and reminders before it starts. A meeting with no
 * date (an instant meeting) asks the same questions right before people join.
 *
 * reminders (meet_rooms.reminders): {offsets: minutes before the start (REMINDER_OFFSETS), host: also e-mail
 * the host (booked meetings)}. They need a date and time, and go to everyone who registered.
 */
final class MeetJoinForms
{
    public const FIELD_TYPES = ['text' => 'Short answer', 'textarea' => 'Paragraph', 'select' => 'Dropdown', 'checkbox' => 'Checkbox'];

    public const PHONE = ['off' => 'Don’t ask', 'optional' => 'Optional', 'required' => 'Required'];

    public const MAX_FIELDS = 10;

    public const MAX_OPTIONS = 20;

    /** Reminder choices: minutes before the start => label. */
    public const REMINDER_OFFSETS = [10080 => '1 week before', 1440 => '1 day before', 180 => '3 hours before', 60 => '1 hour before', 15 => '15 minutes before'];

    /** Registering this close to the start (or later) goes straight into the room, not to the thank-you link. */
    public const STRAIGHT_IN_MINUTES = 15;

    /**
     * The room's form with every key filled in.
     *
     * @return array{enabled: bool, intro: ?string, phone: string, fields: list<array{id: string, label: string, type: string, required: bool, options: list<string>}>, redirectUrl: ?string}
     */
    public static function config(MeetRoom $room): array
    {
        return self::normalize((array) $room->joinForm);
    }

    /** The form is on and the owner's plan includes join forms. */
    public static function active(MeetRoom $room): bool
    {
        return self::config($room)['enabled'] && PaidFeatures::allows(MeetRooms::owner($room), 'joinForm');
    }

    /**
     * Any input (the manage page, stored JSON) as a clean form.
     *
     * @return array{enabled: bool, intro: ?string, phone: string, fields: list<array{id: string, label: string, type: string, required: bool, options: list<string>}>, redirectUrl: ?string}
     */
    public static function normalize(array $input): array
    {
        $fields = [];
        $ids = [];
        foreach (array_slice(array_values(array_filter((array) ($input['fields'] ?? []), 'is_array')), 0, self::MAX_FIELDS) as $i => $field) {
            $label = MeetRooms::clean($field['label'] ?? '', 120);
            if ($label === '') {
                continue;
            }
            $type = array_key_exists((string) ($field['type'] ?? ''), self::FIELD_TYPES) ? (string) $field['type'] : 'text';
            $id = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($field['id'] ?? ''))) ?: 'q'.($i + 1);
            while (in_array($id, $ids, true)) {
                $id .= 'x';
            }
            $ids[] = $id;
            $options = [];
            if ($type === 'select') {
                $raw = is_array($field['options'] ?? null) ? $field['options'] : preg_split('/\r\n|\n|,/', (string) ($field['options'] ?? ''));
                foreach ((array) $raw as $option) {
                    $option = MeetRooms::clean($option, 80);
                    if ($option !== '' && ! in_array($option, $options, true)) {
                        $options[] = $option;
                    }
                }
                $options = array_slice($options, 0, self::MAX_OPTIONS);
                if ($options === []) {
                    $type = 'text';
                }
            }
            $fields[] = ['id' => mb_substr($id, 0, 12), 'label' => $label, 'type' => $type, 'required' => filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOLEAN), 'options' => $options];
        }
        $redirect = trim((string) ($input['redirectUrl'] ?? ''));

        return [
            'enabled' => filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'intro' => MeetRooms::clean($input['intro'] ?? '', 300, true) ?: null,
            'phone' => array_key_exists((string) ($input['phone'] ?? ''), self::PHONE) ? (string) $input['phone'] : 'off',
            'fields' => $fields,
            'redirectUrl' => $redirect !== '' && preg_match('#^https?://#i', $redirect) && filter_var($redirect, FILTER_VALIDATE_URL) ? mb_substr($redirect, 0, 500) : null,
        ];
    }

    /**
     * Validation rules for someone filling the form in.
     *
     * @return array<string, mixed>
     */
    public static function rules(array $config): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'string', 'email:rfc', 'max:190'],
            'phone' => [$config['phone'] === 'required' ? 'required' : 'nullable', 'string', 'max:40', 'regex:/^[0-9+\-\s().]*$/'],
            'tz' => ['nullable', 'string', 'max:64'],
        ];
        foreach ($config['fields'] as $field) {
            $key = 'answers.'.$field['id'];
            $rules[$key] = match ($field['type']) {
                'select' => [$field['required'] ? 'required' : 'nullable', Rule::in($field['options'])],
                'checkbox' => [$field['required'] ? 'accepted' : 'nullable'],
                'textarea' => [$field['required'] ? 'required' : 'nullable', 'string', 'max:2000'],
                default => [$field['required'] ? 'required' : 'nullable', 'string', 'max:300'],
            };
        }

        return $rules;
    }

    /**
     * Friendly messages and names for the rules above.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public static function messages(array $config): array
    {
        $attributes = ['name' => 'your name', 'email' => 'your e-mail', 'phone' => 'your phone number'];
        foreach ($config['fields'] as $field) {
            $attributes['answers.'.$field['id']] = '“'.$field['label'].'”';
        }

        return [[
            'name.required' => 'Type your name.',
            'email.required' => 'Type your e-mail so the host can reach you.',
            'email.email' => 'That e-mail doesn’t look right.',
            'phone.regex' => 'A phone number has only digits, spaces and + - ( ).',
            '*.accepted' => 'Tick :attribute to go on.',
        ], $attributes];
    }

    /**
     * The answers to keep: field id => {label, value}, in the form's order.
     *
     * @return array<string, array{label: string, value: string}>
     */
    public static function answers(array $config, array $input): array
    {
        $out = [];
        foreach ($config['fields'] as $field) {
            $value = $input[$field['id']] ?? null;
            if ($field['type'] === 'checkbox') {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No';
            } else {
                $value = MeetRooms::clean($value, $field['type'] === 'textarea' ? 2000 : 300, $field['type'] === 'textarea');
            }
            $out[$field['id']] = ['label' => $field['label'], 'value' => (string) $value];
        }

        return $out;
    }

    /**
     * The room's reminders, cleaned.
     *
     * @return array{offsets: list<int>, host: bool}
     */
    public static function reminders(MeetRoom $room): array
    {
        $stored = (array) $room->reminders;
        $offsets = array_values(array_unique(array_map('intval', array_filter((array) ($stored['offsets'] ?? []), 'is_numeric'))));
        $offsets = array_values(array_filter($offsets, fn (int $m) => array_key_exists($m, self::REMINDER_OFFSETS)));
        rsort($offsets);

        return ['offsets' => $offsets, 'host' => filter_var($stored['host'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    /** Reminders will go out: a date and time, at least one reminder, and a plan that includes them. */
    public static function remindersActive(MeetRoom $room): bool
    {
        return $room->scheduledAt !== null && self::reminders($room)['offsets'] !== []
            && PaidFeatures::allows(MeetRooms::owner($room), 'reminders');
    }

    /** After registering: straight into the room (no date, live, or starting within 15 minutes) rather than to a thank-you page. */
    public static function goesStraightIn(MeetRoom $room): bool
    {
        return $room->scheduledAt === null || $room->isLive()
            || $room->scheduledAt->lte(now()->addMinutes(self::STRAIGHT_IN_MINUTES));
    }
}

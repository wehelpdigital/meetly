<?php

namespace App\Services\Meet;

use App\Models\MeetRoom;
use Illuminate\Validation\Rule;

/**
 * A meeting's join form and reminders.
 *
 * joinForm (meet_rooms.joinForm):
 *   enabled      guests fill it in before they come in
 *   intro        a line above the form
 *   phone        off | optional | required (name and e-mail are always asked)
 *   fields       up to 25 blocks: {id, label, type (TYPES), required, options (choice types), help, placeholder}.
 *                heading and info are not questions: a heading (label, help: a line under it) and a paragraph of
 *                text (help); they are shown but never answered
 *   redirectUrl  a scheduled meeting only: where people go after registering (your thank-you page)
 *
 * A scheduled meeting's form is a registration: people sign up ahead, get a
 * personal link by e-mail and reminders before it starts. A meeting with no
 * date (an instant meeting) asks the same questions right before people join.
 *
 * reminders (meet_rooms.reminders): {offsets: minutes before the start (the REMINDER_OFFSETS presets, or any
 * time from MIN_REMINDER_MINUTES to MAX_REMINDER_MINUTES; up to MAX_REMINDERS), host: also e-mail the host
 * (booked meetings)}. They need a date and time, and go to everyone who registered.
 */
final class MeetJoinForms
{
    /** Every kind of block the form builder offers: type => name. */
    public const TYPES = [
        'text' => 'Short answer',
        'textarea' => 'Paragraph',
        'email' => 'E-mail',
        'phone' => 'Phone number',
        'number' => 'Number',
        'url' => 'Website',
        'date' => 'Date',
        'select' => 'Dropdown',
        'radio' => 'Multiple choice',
        'checkboxes' => 'Checkboxes',
        'checkbox' => 'Tick box',
        'heading' => 'Heading',
        'info' => 'Text',
    ];

    /** The types booking pages offer (their builder is simpler). */
    public const FIELD_TYPES = ['text' => 'Short answer', 'textarea' => 'Paragraph', 'select' => 'Dropdown', 'checkbox' => 'Checkbox'];

    /** Questions people pick their answer(s) from a list in. */
    public const CHOICE_TYPES = ['select', 'radio', 'checkboxes'];

    /** Blocks that are shown but never answered. */
    public const BLOCK_TYPES = ['heading', 'info'];

    public const PHONE = ['off' => 'Don’t ask', 'optional' => 'Optional', 'required' => 'Required'];

    public const MAX_FIELDS = 25;

    public const MAX_OPTIONS = 20;

    /** Reminder choices: minutes before the start => label. */
    public const REMINDER_OFFSETS = [10080 => '1 week before', 1440 => '1 day before', 180 => '3 hours before', 60 => '1 hour before', 15 => '15 minutes before'];

    /** A meeting can have this many reminders. */
    public const MAX_REMINDERS = 6;

    /** A custom reminder goes at least 5 minutes and at most 30 days before the start. */
    public const MIN_REMINDER_MINUTES = 5;

    public const MAX_REMINDER_MINUTES = 43200;

    /** Registering this close to the start (or later) goes straight into the room, not to the thank-you link. */
    public const STRAIGHT_IN_MINUTES = 15;

    /**
     * The room's form with every key filled in.
     *
     * @return array{enabled: bool, intro: ?string, phone: string, fields: list<array{id: string, label: string, type: string, required: bool, options: list<string>, help: ?string, placeholder: ?string}>, redirectUrl: ?string}
     */
    public static function config(MeetRoom $room): array
    {
        return self::normalize((array) $room->joinForm);
    }

    /** The form is on (and the owner's account is not on hold). */
    public static function active(MeetRoom $room): bool
    {
        return self::config($room)['enabled'] && MeetRooms::ownerActive($room);
    }

    /**
     * Any input (the manage page, stored JSON) as a clean form.
     *
     * @return array{enabled: bool, intro: ?string, phone: string, fields: list<array{id: string, label: string, type: string, required: bool, options: list<string>, help: ?string, placeholder: ?string}>, redirectUrl: ?string}
     */
    public static function normalize(array $input): array
    {
        $fields = [];
        $ids = [];
        foreach (array_slice(array_values(array_filter((array) ($input['fields'] ?? []), 'is_array')), 0, self::MAX_FIELDS) as $i => $field) {
            $type = array_key_exists((string) ($field['type'] ?? ''), self::TYPES) ? (string) $field['type'] : 'text';
            $label = MeetRooms::clean($field['label'] ?? '', 120);
            $help = MeetRooms::clean($field['help'] ?? '', $type === 'info' ? 1000 : 300, true) ?: null;
            if ($type === 'info' ? $help === null : $label === '') {
                continue;
            }
            $id = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($field['id'] ?? ''))) ?: 'q'.($i + 1);
            $id = mb_substr($id, 0, 12);
            while (in_array($id, $ids, true)) {
                $id = mb_substr($id, 0, 11).'x';
                if (in_array($id, $ids, true)) {
                    $id = 'q'.substr(md5($id.count($ids)), 0, 8);
                }
            }
            $ids[] = $id;
            $options = [];
            if (in_array($type, self::CHOICE_TYPES, true)) {
                $raw = is_array($field['options'] ?? null) ? $field['options'] : preg_split('/\r\n|\n|,/', (string) ($field['options'] ?? ''));
                foreach ((array) $raw as $option) {
                    $option = MeetRooms::clean($option, 80);
                    if ($option !== '' && ! in_array($option, $options, true)) {
                        $options[] = $option;
                    }
                }
                $options = array_slice($options, 0, self::MAX_OPTIONS);
                if ($options === []) {
                    $type = $type === 'checkboxes' ? 'checkbox' : 'text';
                }
            }
            $isBlock = in_array($type, self::BLOCK_TYPES, true);
            $placeholder = in_array($type, ['text', 'textarea', 'email', 'phone', 'number', 'url'], true) ? (MeetRooms::clean($field['placeholder'] ?? '', 120) ?: null) : null;
            $fields[] = [
                'id' => $id,
                'label' => $label,
                'type' => $type,
                'required' => ! $isBlock && filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'options' => $options,
                'help' => $help,
                'placeholder' => $placeholder,
            ];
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
     * The form's questions: its fields without headings and text blocks.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    public static function questions(array $fields): array
    {
        return array_values(array_filter($fields, fn (array $field) => ! in_array($field['type'] ?? 'text', self::BLOCK_TYPES, true)));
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
        foreach (self::questions($config['fields']) as $field) {
            $key = 'answers.'.$field['id'];
            $need = $field['required'] ? 'required' : 'nullable';
            $rules[$key] = match ($field['type']) {
                'select', 'radio' => [$need, 'string', Rule::in($field['options'])],
                'checkboxes' => [$need, 'array', $field['required'] ? 'min:1' : 'min:0', 'max:'.self::MAX_OPTIONS],
                'checkbox' => [$field['required'] ? 'accepted' : 'nullable'],
                'textarea' => [$need, 'string', 'max:2000'],
                'email' => [$need, 'string', 'email:rfc', 'max:190'],
                'phone' => [$need, 'string', 'max:40', 'regex:/^[0-9+\-\s().]*$/'],
                'number' => [$need, 'numeric', 'between:-999999999999,999999999999'],
                'url' => [$need, 'string', 'max:500', 'url:http,https'],
                'date' => [$need, 'date_format:Y-m-d', 'after:1900-01-01', 'before:2200-01-01'],
                default => [$need, 'string', 'max:300'],
            };
            if ($field['type'] === 'checkboxes') {
                $rules[$key.'.*'] = ['string', Rule::in($field['options'])];
            }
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
        foreach (self::questions($config['fields']) as $field) {
            $attributes['answers.'.$field['id']] = '“'.$field['label'].'”';
            $attributes['answers.'.$field['id'].'.*'] = '“'.$field['label'].'”';
        }

        return [[
            'name.required' => 'Type your name.',
            'email.required' => 'Type your e-mail so the host can reach you.',
            'email.email' => 'That e-mail doesn’t look right.',
            'phone.regex' => 'A phone number has only digits, spaces and + - ( ).',
            '*.accepted' => 'Tick :attribute to go on.',
            'answers.*.accepted' => 'Tick :attribute to go on.',
            'answers.*.required' => 'Please answer :attribute.',
            'answers.*.min' => 'Pick at least one answer for :attribute.',
            'answers.*.email' => ':attribute needs an e-mail address, like name@example.com.',
            'answers.*.regex' => ':attribute can have only digits, spaces and + - ( ).',
            'answers.*.numeric' => ':attribute needs a number.',
            'answers.*.between' => ':attribute needs a smaller number.',
            'answers.*.url' => ':attribute needs a full web address, like https://example.com.',
            'answers.*.date_format' => ':attribute needs a date.',
            'answers.*.after' => ':attribute needs a real date.',
            'answers.*.before' => ':attribute needs a real date.',
            'answers.*.in' => 'Pick one of the choices for :attribute.',
            'answers.*.*.in' => 'Pick from the choices for :attribute.',
        ], $attributes];
    }

    /**
     * The answers to keep: field id => {label, value}, in the form's order (headings and text blocks have none).
     * Several ticked boxes are kept as one value: "A, B".
     *
     * @return array<string, array{label: string, value: string}>
     */
    public static function answers(array $config, array $input): array
    {
        $out = [];
        foreach (self::questions($config['fields']) as $field) {
            $value = $input[$field['id']] ?? null;
            $value = match ($field['type']) {
                'checkbox' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No',
                'checkboxes' => implode(', ', array_values(array_intersect($field['options'], array_map('strval', array_filter((array) $value, 'is_scalar'))))),
                'textarea' => MeetRooms::clean($value, 2000, true),
                'email' => mb_strtolower(MeetRooms::clean($value, 190)),
                'url' => MeetRooms::clean($value, 500),
                default => MeetRooms::clean($value, 300),
            };
            $out[$field['id']] = ['label' => $field['label'], 'value' => (string) $value];
        }

        return $out;
    }

    /**
     * The room's reminders, cleaned: offsets in minutes before the start, longest first.
     *
     * @return array{offsets: list<int>, host: bool}
     */
    public static function reminders(MeetRoom $room): array
    {
        $stored = (array) $room->reminders;

        return ['offsets' => self::cleanOffsets((array) ($stored['offsets'] ?? [])), 'host' => filter_var($stored['host'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    /**
     * Reminder times as minutes before the start: whole numbers in range, no repeats, longest first, at most MAX_REMINDERS.
     *
     * @param  array<mixed>  $offsets
     * @return list<int>
     */
    public static function cleanOffsets(array $offsets): array
    {
        $minutes = array_values(array_unique(array_map('intval', array_filter($offsets, 'is_numeric'))));
        $minutes = array_values(array_filter($minutes, fn (int $m) => $m >= self::MIN_REMINDER_MINUTES && $m <= self::MAX_REMINDER_MINUTES));
        rsort($minutes);

        return array_slice($minutes, 0, self::MAX_REMINDERS);
    }

    /** "1 day before", "2 days before", "90 minutes before". */
    public static function offsetLabel(int $minutes): string
    {
        return self::REMINDER_OFFSETS[$minutes] ?? self::amount($minutes).' before';
    }

    /** "tomorrow", "in 1 hour", "in 2 days", "in 90 minutes". */
    public static function soonLabel(int $minutes): string
    {
        return match ($minutes) {
            10080 => 'in a week',
            1440 => 'tomorrow',
            default => 'in '.self::amount($minutes),
        };
    }

    /** Reminders will go out: a date and time, at least one reminder, and an owner whose account is not on hold. */
    public static function remindersActive(MeetRoom $room): bool
    {
        return $room->scheduledAt !== null && self::reminders($room)['offsets'] !== []
            && MeetRooms::ownerActive($room);
    }

    /** After registering: straight into the room (no date, live, or starting within 15 minutes) rather than to a thank-you page. */
    public static function goesStraightIn(MeetRoom $room): bool
    {
        return $room->scheduledAt === null || $room->isLive()
            || $room->scheduledAt->lte(now()->addMinutes(self::STRAIGHT_IN_MINUTES));
    }

    /** "1 week", "2 days", "3 hours", "90 minutes": whole weeks, days or hours when it divides evenly. */
    private static function amount(int $minutes): string
    {
        foreach ([10080 => 'week', 1440 => 'day', 60 => 'hour'] as $size => $unit) {
            if ($minutes >= $size && $minutes % $size === 0) {
                $n = intdiv($minutes, $size);

                return $n.' '.$unit.($n === 1 ? '' : 's');
            }
        }

        return $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
    }
}

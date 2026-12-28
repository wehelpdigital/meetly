<?php

namespace App\Services\Crm;

use App\Models\CrmContact;
use App\Models\CrmField;
use App\Services\Meet\MeetJoinForms;
use Illuminate\Database\QueryException;

/**
 * The account's contact fields, and join-form answers kept in them.
 *
 * A question is kept in the field its meeting's settings map it to (Crm: map, question id => field key; '' = not
 * kept), else in a field of its own name, made the first time someone answers it: "Company" → company. The newest
 * answer that says something wins; an empty answer never wipes a value.
 */
final class CrmFields
{
    /** In the step's form: "a field of its own name" (the default). */
    public const AUTO = '*';

    /** A join-form question's type → the field type its answers are kept as. */
    public const TYPE_FOR_QUESTION = [
        'text' => 'text', 'textarea' => 'textarea', 'email' => 'email', 'phone' => 'phone', 'number' => 'number',
        'url' => 'url', 'date' => 'date', 'select' => 'choice', 'radio' => 'choice', 'checkboxes' => 'choice', 'checkbox' => 'yes_no',
    ];

    /** @return list<string> the account's field keys */
    public static function keys(int $ownerId): array
    {
        return CrmField::where('user_id', $ownerId)->pluck('key')->all();
    }

    /**
     * Keeps a form's answers on a contact.
     *
     * @param  list<array<string, mixed>>  $fields  the form's blocks (MeetJoinForms format)
     * @param  array<string, mixed>  $answers  question id => {label, value}
     * @param  array<string, string>  $map  question id => field key ('' = not kept)
     * @param  bool  $onlyBlanks  fill in only fields the contact has no value in yet (crm:backfill, going from the
     *                            newest answers back, so an older answer never replaces a newer one)
     */
    public static function keep(CrmContact $contact, array $fields, array $answers, array $map, bool $onlyBlanks = false): void
    {
        $values = (array) $contact->fields;
        $changed = false;
        foreach (MeetJoinForms::questions($fields) as $question) {
            $id = (string) ($question['id'] ?? '');
            $answer = $answers[$id] ?? null;
            $value = trim((string) (is_array($answer) ? ($answer['value'] ?? '') : $answer));
            if ($id === '' || $value === '') {
                continue;
            }
            $key = array_key_exists($id, $map) ? $map[$id] : self::AUTO;
            if ($key === '') {
                continue;
            }
            $field = $key === self::AUTO
                ? self::forQuestion((int) $contact->user_id, $question)
                : CrmField::where('user_id', $contact->user_id)->where('key', $key)->first();
            if (! $field) {
                continue;
            }
            if ($onlyBlanks && trim((string) ($values[$field->key] ?? '')) !== '') {
                continue;
            }
            if (($values[$field->key] ?? null) !== $value) {
                $values[$field->key] = mb_substr($value, 0, 2000);
                $changed = true;
            }
        }
        if ($changed) {
            $contact->forceFill(['fields' => $values])->save();
        }
    }

    /**
     * The account's field a question is kept in by default: the one of its name, made when there is none yet
     * (null when the account already has the most fields it may).
     *
     * @param  array<string, mixed>  $question
     */
    public static function forQuestion(int $ownerId, array $question): ?CrmField
    {
        $label = mb_substr(trim((string) ($question['label'] ?? '')), 0, 120) ?: 'Answer';
        $key = Crm::keyFor($label);
        $field = CrmField::where('user_id', $ownerId)->where('key', $key)->first();
        if ($field) {
            return $field;
        }
        $count = CrmField::where('user_id', $ownerId)->count();
        if ($count >= CrmField::MAX_PER_ACCOUNT) {
            return null;
        }
        $type = self::TYPE_FOR_QUESTION[$question['type'] ?? 'text'] ?? 'text';
        try {
            return CrmField::create([
                'user_id' => $ownerId,
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'options' => $type === 'choice' ? array_values((array) ($question['options'] ?? [])) : null,
                'position' => $count,
            ]);
        } catch (QueryException) {
            return CrmField::where('user_id', $ownerId)->where('key', $key)->first(); // made at the same moment
        }
    }

    /**
     * A form's questions with the field each is kept in now, for the step's mapping list.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, string>  $map
     * @return list<array{id: string, label: string, type: string, key: string}> key: a field key, AUTO or ''
     */
    public static function mapping(array $fields, array $map): array
    {
        return array_map(fn (array $question) => [
            'id' => (string) $question['id'],
            'label' => (string) $question['label'],
            'type' => (string) $question['type'],
            'key' => array_key_exists((string) $question['id'], $map) ? $map[(string) $question['id']] : self::AUTO,
        ], MeetJoinForms::questions($fields));
    }
}

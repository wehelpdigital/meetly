<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Services\Crm\Crm;
use App\Services\Crm\CrmFields;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Contacts from a spreadsheet (CSV, comma or semicolon). The page reads the first lines in the browser and asks
 * what each column is (map[column number]): email, name, phone, notes, tags (several, split by commas), a contact
 * field (field:{key}), a new field named after the column (new), or skip. Rows are merged by e-mail like
 * everything else (Crm::remember): what a row says fills in and updates the contact, an empty cell wipes nothing.
 * Rows without an e-mail are skipped. Every imported contact can get tags too (tags[], newTags[]).
 */
class ContactImportController extends Controller
{
    /** At most this many rows in one file. */
    public const MAX_ROWS = 10000;

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->validateWithBag('import', [
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt'],
            'map' => ['required', 'array', 'max:100'],
            'map.*' => ['nullable', 'string', 'max:80'],
            'header' => ['nullable', 'boolean'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['integer'],
            'newTags' => ['nullable', 'array', 'max:20'],
            'newTags.*' => ['string', 'max:'.CrmTag::MAX_NAME],
        ], [
            'file.required' => 'Pick the spreadsheet to import (a CSV file).',
            'file.mimes' => 'Save the spreadsheet as CSV first (File › Save as › CSV), then pick that file.',
            'file.max' => 'The file can be up to 5 MB.',
        ]);
        $map = array_map(fn ($v) => (string) $v, (array) $request->input('map', []));
        if (! in_array('email', $map, true)) {
            return back()->withErrors(['map' => 'Say which column has the e-mails: it is how LemonJuice knows people again.'], 'import');
        }

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);
        if (str_starts_with($first, "\xEF\xBB\xBF")) {
            fread($handle, 3);
        }
        $header = $request->boolean('header', true) ? (fgetcsv($handle, null, $delimiter, '"', '') ?: []) : [];

        // the columns that are contact fields: an existing one, or one made from the column's name
        $fieldKeys = [];
        foreach ($map as $column => $target) {
            if ($target === 'new') {
                $field = CrmFields::forQuestion($user->id, ['label' => (string) ($header[(int) $column] ?? 'Column '.((int) $column + 1)), 'type' => 'text']);
                $fieldKeys[(int) $column] = $field?->key;
            } elseif (str_starts_with($target, 'field:')) {
                $key = substr($target, 6);
                $fieldKeys[(int) $column] = CrmField::where('user_id', $user->id)->where('key', $key)->exists() ? $key : null;
            }
        }
        $extraTags = $this->tagIds($request);

        $added = $updated = $skipped = $rows = 0;
        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($row === [null] || ++$rows > self::MAX_ROWS) {
                if ($rows > self::MAX_ROWS) {
                    break;
                }

                continue;
            }
            $cell = fn (string $what) => trim((string) ($row[(int) array_search($what, $map, true)] ?? ''));
            $email = mb_strtolower($cell('email'));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped++;

                continue;
            }
            DB::transaction(function () use ($user, $row, $map, $cell, $email, $fieldKeys, $extraTags, &$added, &$updated) {
                $had = CrmContact::forUser($user->id)->where('email', $email)->exists();
                $contact = Crm::remember($user->id, ['email' => $email, 'name' => in_array('name', $map, true) ? $cell('name') : null, 'phone' => in_array('phone', $map, true) ? $cell('phone') : null], 'import');
                if (! $contact) {
                    return;
                }
                $had ? $updated++ : $added++;
                $values = (array) $contact->fields;
                foreach ($fieldKeys as $column => $key) {
                    $value = trim((string) ($row[$column] ?? ''));
                    if ($key && $value !== '') {
                        $values[$key] = mb_substr($value, 0, 2000);
                    }
                }
                $changes = ['fields' => $values ?: null];
                if (in_array('notes', $map, true) && $cell('notes') !== '' && trim((string) $contact->notes) === '') {
                    $changes['notes'] = mb_substr($cell('notes'), 0, 5000);
                }
                $contact->forceFill($changes)->save();
                $tags = $extraTags;
                if (in_array('tags', $map, true)) {
                    foreach (preg_split('/[,;|]/', $cell('tags')) ?: [] as $name) {
                        if (($tag = Crm::tag($user->id, $name))) {
                            $tags[] = (int) $tag->id;
                        }
                    }
                }
                Crm::addTags($contact, $tags);
            });
        }
        fclose($handle);

        $message = 'Imported: '.$added.' new, '.$updated.' already there and brought up to date'.($skipped ? ', '.$skipped.' skipped (no e-mail)' : '').'.';
        if ($rows > self::MAX_ROWS) {
            $message .= ' Only the first '.number_format(self::MAX_ROWS).' rows were read: import the rest as another file.';
        }

        return redirect()->route('contacts.index')->with('success', $message);
    }

    /** @return list<int> */
    private function tagIds(Request $request): array
    {
        $userId = (int) $request->user()->id;
        $ids = CrmTag::where('user_id', $userId)->whereIn('id', array_map('intval', array_filter((array) $request->input('tags', []), 'is_numeric')))->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ((array) $request->input('newTags', []) as $name) {
            if (is_string($name) && ($tag = Crm::tag($userId, $name))) {
                $ids[] = (int) $tag->id;
            }
        }

        return array_values(array_unique($ids));
    }
}

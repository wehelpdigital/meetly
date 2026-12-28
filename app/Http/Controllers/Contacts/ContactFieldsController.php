<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\BookingPage;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\MeetRoom;
use App\Services\Crm\Crm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The account's contact fields: most are made from join-form questions the first time someone answers them;
 * the owner adds their own, renames them, changes their type and deletes them. Deleting one takes its values off
 * every contact, and a meeting that kept a question in it keeps that question in a field of its own name again.
 */
class ContactFieldsController extends Controller
{
    public function index(Request $request): View
    {
        $userId = (int) $request->user()->id;
        $fields = CrmField::where('user_id', $userId)->orderBy('position')->orderBy('label')->get();
        $filled = [];
        foreach ($fields as $field) {
            $filled[$field->key] = CrmContact::forUser($userId)->whereNotNull('fields->'.$field->key)->count();
        }

        return view('contacts.fields', ['fields' => $fields, 'filled' => $filled]);
    }

    public function store(Request $request): RedirectResponse
    {
        $userId = (int) $request->user()->id;
        $data = $request->validateWithBag('field', $this->rules(), $this->messages());
        $key = Crm::keyFor($data['label']);
        if (CrmField::where('user_id', $userId)->where('key', $key)->exists()) {
            return back()->withErrors(['label' => 'You already have a field with that name.'], 'field')->withInput();
        }
        $count = CrmField::where('user_id', $userId)->count();
        if ($count >= CrmField::MAX_PER_ACCOUNT) {
            return back()->with('error', 'You have '.CrmField::MAX_PER_ACCOUNT.' fields, the most an account keeps. Delete one first.');
        }
        CrmField::create([
            'user_id' => $userId, 'key' => $key, 'label' => trim($data['label']), 'type' => $data['type'],
            'options' => $data['type'] === 'choice' ? $this->options($data['options'] ?? '') : null, 'position' => $count,
        ]);

        return back()->with('success', 'Field “'.trim($data['label']).'” added.');
    }

    public function update(Request $request, int $field): RedirectResponse
    {
        $model = $this->field($request, $field);
        $data = $request->validateWithBag('field', $this->rules(), $this->messages());
        $model->forceFill([
            'label' => trim($data['label']), 'type' => $data['type'],
            'options' => $data['type'] === 'choice' ? $this->options($data['options'] ?? '') : null,
        ])->save();

        return back()->with('success', 'Field saved. Its key stays “'.$model->key.'”, so nothing kept in it moves.');
    }

    public function destroy(Request $request, int $field): RedirectResponse
    {
        $model = $this->field($request, $field);
        $userId = (int) $request->user()->id;
        DB::transaction(function () use ($model, $userId) {
            CrmContact::forUser($userId)->whereNotNull('fields->'.$model->key)->chunkById(500, function ($contacts) use ($model) {
                foreach ($contacts as $contact) {
                    $values = (array) $contact->fields;
                    unset($values[$model->key]);
                    $contact->forceFill(['fields' => $values ?: null])->save();
                }
            });
            foreach ([MeetRoom::where('usersId', $userId), BookingPage::where('usersId', $userId)] as $query) {
                foreach ($query->whereNotNull('crm')->get(['id', 'crm']) as $owner) {
                    $crm = (array) $owner->crm;
                    $map = array_filter((array) ($crm['map'] ?? []), fn ($key) => $key !== $model->key);
                    if ($map !== (array) ($crm['map'] ?? [])) {
                        $owner->forceFill(['crm' => ['map' => $map] + $crm])->save();
                    }
                }
            }
            $model->delete();
        });

        return back()->with('success', 'Field “'.$model->label.'” deleted, with what it held.');
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_keys(CrmField::TYPES))],
            'options' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['label.required' => 'Give the field a name, like “Company”.'];
    }

    /** @return list<string> */
    private function options(string $text): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map(fn ($o) => mb_substr(trim($o), 0, 80), preg_split('/\r\n|\n|,/', $text) ?: [])))), 0, 50);
    }

    private function field(Request $request, int $id): CrmField
    {
        return CrmField::where('user_id', $request->user()->id)->findOrFail($id);
    }
}

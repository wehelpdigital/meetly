<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\BookingPage;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Services\Crm\Crm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The account's contact tags: how many people have each, rename and recolour them, merge one into another
 * (its people get the other, it goes), and delete them (the people stay). A meeting that picked a deleted or
 * merged tag stops using it (merged: uses the one it went into).
 */
class ContactTagsController extends Controller
{
    public function index(Request $request): View
    {
        $tags = CrmTag::where('user_id', $request->user()->id)->withCount('contacts')->orderBy('name')->get();

        return view('contacts.tags', ['tags' => $tags]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validateWithBag('tag', [
            'name' => ['required', 'string', 'max:'.CrmTag::MAX_NAME, Rule::unique('crm_tags', 'name')->where('user_id', $user->id)],
            'color' => ['required', Rule::in(array_keys(CrmTag::COLORS))],
        ], $this->messages());
        if (CrmTag::where('user_id', $user->id)->count() >= CrmTag::MAX_PER_ACCOUNT) {
            return back()->with('error', 'You have '.CrmTag::MAX_PER_ACCOUNT.' tags, the most an account keeps. Merge or delete some first.');
        }
        $tag = Crm::tag($user->id, $data['name']);
        $tag?->forceFill(['color' => $data['color']])->save();

        return back()->with('success', 'Tag “'.$tag?->name.'” made.');
    }

    public function update(Request $request, int $tag): RedirectResponse
    {
        $user = $request->user();
        $model = $this->tag($request, $tag);
        $data = $request->validateWithBag('tag', [
            'name' => ['required', 'string', 'max:'.CrmTag::MAX_NAME, Rule::unique('crm_tags', 'name')->where('user_id', $user->id)->ignore($model->id)],
            'color' => ['required', Rule::in(array_keys(CrmTag::COLORS))],
        ], $this->messages());
        $model->forceFill(['name' => trim(preg_replace('/\s+/u', ' ', strip_tags($data['name'])) ?? ''), 'color' => $data['color']])->save();

        return back()->with('success', 'Tag saved.');
    }

    public function merge(Request $request, int $tag): RedirectResponse
    {
        $user = $request->user();
        $from = $this->tag($request, $tag);
        $request->validate(['into' => ['required', 'integer', Rule::notIn([$from->id])]], ['into.required' => 'Pick the tag to merge it into.', 'into.not_in' => 'Pick another tag.']);
        $into = CrmTag::where('user_id', $user->id)->findOrFail($request->integer('into'));

        DB::transaction(function () use ($from, $into, $user) {
            $have = DB::table('crm_contact_tag')->where('tag_id', $into->id)->pluck('contact_id')->all();
            DB::table('crm_contact_tag')->where('tag_id', $from->id)->whereNotIn('contact_id', $have)->update(['tag_id' => $into->id]);
            DB::table('crm_contact_tag')->where('tag_id', $from->id)->delete();
            self::replaceInRooms($user->id, $from->id, $into->id);
            $from->delete();
        });

        return redirect()->route('contacts.tags.index')->with('success', '“'.$from->name.'” is merged into “'.$into->name.'”.');
    }

    public function destroy(Request $request, int $tag): RedirectResponse
    {
        $model = $this->tag($request, $tag);
        DB::transaction(function () use ($model, $request) {
            DB::table('crm_contact_tag')->where('tag_id', $model->id)->delete();
            self::replaceInRooms($request->user()->id, $model->id, null);
            $model->delete();
        });

        return redirect()->route('contacts.tags.index')->with('success', 'Tag “'.$model->name.'” deleted. Its people stay in your contacts.');
    }

    /** The meetings (and booking pages) that put a tag on their people: another one instead, or none. */
    public static function replaceInRooms(int $ownerId, int $tagId, ?int $with): void
    {
        $swap = function (?array $crm) use ($tagId, $with): ?array {
            if (! is_array($crm) || ! in_array($tagId, array_map('intval', (array) ($crm['tags'] ?? [])), true)) {
                return null;
            }
            $tags = array_values(array_diff(array_map('intval', (array) $crm['tags']), [$tagId]));
            if ($with !== null && ! in_array($with, $tags, true)) {
                $tags[] = $with;
            }

            return ['tags' => $tags] + $crm;
        };
        foreach (MeetRoom::where('usersId', $ownerId)->whereNotNull('crm')->get(['id', 'crm']) as $room) {
            if (($crm = $swap($room->crm)) !== null) {
                $room->forceFill(['crm' => $crm])->save();
            }
        }
        foreach (BookingPage::where('usersId', $ownerId)->whereNotNull('crm')->get(['id', 'crm']) as $page) {
            if (($crm = $swap($page->crm)) !== null) {
                $page->forceFill(['crm' => $crm])->save();
            }
        }
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'name.required' => 'Give the tag a name.',
            'name.unique' => 'You already have a tag with that name.',
            'name.max' => 'A tag’s name can be up to '.CrmTag::MAX_NAME.' characters.',
        ];
    }

    private function tag(Request $request, int $id): CrmTag
    {
        return CrmTag::where('user_id', $request->user()->id)->findOrFail($id);
    }
}

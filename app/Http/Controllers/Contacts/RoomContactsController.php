<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\CrmActivity;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Services\Crm\Crm;
use App\Services\Crm\CrmFields;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A meeting's or webinar's Contacts step (a tab of its page, and a step of setting it up: MeetSetup): whether its
 * people go to the owner's contacts, tagged with its name and the tags picked (or made here), and where their
 * join-form answers are kept. A booking page has the same settings in its own form (BookingPagesController).
 */
class RoomContactsController extends Controller
{
    /**
     * What the step shows for a meeting (or a booking page: $page).
     *
     * @return array{settings: array<string, mixed>, tags: list<array{id: int, name: string, color: string}>, fields: array<string, string>, mapping: list<array<string, string>>, tagName: string, formOn: bool, page: ?array{title: string, url: string}, contacts: int, listUrl: ?string}
     */
    public static function forPage(MeetRoom|BookingPage $model): array
    {
        $ownerId = (int) $model->usersId;
        $page = $model instanceof BookingPage ? $model : ($model->bookingId ? Booking::find($model->bookingId)?->page : null);
        $settings = $page ? Crm::pageSettings($page) : Crm::settings($model);
        $form = $page ? $page->form() : MeetJoinForms::config($model);

        return [
            'settings' => $settings,
            'tags' => CrmTag::where('user_id', $ownerId)->orderBy('name')->get()->map->toClient()->all(),
            'fields' => CrmField::where('user_id', $ownerId)->orderBy('position')->orderBy('label')->pluck('label', 'key')->all(),
            'mapping' => CrmFields::mapping($form['fields'], $settings['map']),
            'tagName' => $model instanceof MeetRoom ? Crm::tagName($model) : (string) $model->title,
            'formOn' => (bool) $form['enabled'],
            // a booked meeting follows its booking page: the step says so and links there
            'page' => $model instanceof MeetRoom && $page ? ['title' => (string) $page->title, 'url' => route('bookings.edit', $page->id)] : null,
            'contacts' => $model instanceof MeetRoom ? CrmActivity::where('user_id', $ownerId)->where('room_id', $model->id)->distinct()->count('contact_id') : 0,
            'listUrl' => $model instanceof MeetRoom ? route('contacts.index', ['meeting' => $model->id]) : null,
        ];
    }

    public function save(Request $request, int $room): RedirectResponse
    {
        $model = MeetRoom::active()->forUser($request->user()->id)->findOrFail($room);
        $request->validateWithBag('crm', self::rules(), self::messages());
        $settings = Crm::fromForm((array) $request->input('crm', []), $request->user());
        $model->forceFill(['crm' => $settings])->save();

        return MeetSetup::after($request, $model, 'crm')->with('success', $settings['on']
            ? 'Its people go to your contacts.'
            : 'Its people are not added to your contacts. The ones already there stay.');
    }

    /**
     * The step's fields (also part of a booking page's form).
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'crm' => ['nullable', 'array'],
            'crm.on' => ['nullable', 'boolean'],
            'crm.tagRoom' => ['nullable', 'boolean'],
            'crm.fields' => ['nullable', 'boolean'],
            'crm.tags' => ['nullable', 'array', 'max:'.Crm::MAX_ROOM_TAGS],
            'crm.tags.*' => ['integer'],
            'crm.newTags' => ['nullable', 'array', 'max:'.Crm::MAX_ROOM_TAGS],
            'crm.newTags.*' => ['string', 'max:'.CrmTag::MAX_NAME],
            'crm.map' => ['nullable', 'array', 'max:'.MeetJoinForms::MAX_FIELDS],
            'crm.map.*' => ['nullable', 'string', 'max:60'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'crm.tags.max' => 'Pick up to '.Crm::MAX_ROOM_TAGS.' tags.',
            'crm.newTags.max' => 'Make up to '.Crm::MAX_ROOM_TAGS.' tags at once.',
            'crm.newTags.*.max' => 'A tag’s name can be up to '.CrmTag::MAX_NAME.' characters.',
        ];
    }
}

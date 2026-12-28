<?php

namespace App\Services\Crm;

use App\Models\CrmContact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The contacts list's search, filters and order, the same for the page, its spreadsheet and "all that match":
 *
 *   q        name, e-mail or phone
 *   tag      one of the account's tags (id)
 *   meeting  one of its meetings or webinars (room id): people who registered for it, came, booked it…
 *   source   where they first came from (CrmContact::SOURCES)
 *   did      came (joined), noshow (registered but never came), clicked (a product), code (typed one), booked;
 *            with a meeting: in that meeting
 *   sort     recent (last seen, the default) | newest (added) | name | email
 */
final class ContactSearch
{
    public const DID = [
        'came' => 'Came in',
        'noshow' => 'Registered, didn’t come',
        'clicked' => 'Clicked a product',
        'code' => 'Typed a product code',
        'booked' => 'Booked a time',
    ];

    public const SORTS = ['recent' => 'Last seen', 'newest' => 'Newest', 'name' => 'Name', 'email' => 'E-mail'];

    /**
     * The filters a request asks for, cleaned.
     *
     * @return array{q: string, tag: ?int, meeting: ?int, source: ?string, did: ?string, sort: string}
     */
    public static function filters(Request $request): array
    {
        $q = mb_substr(trim((string) $request->input('q', '')), 0, 120);
        $source = (string) $request->input('source', '');
        $did = (string) $request->input('did', '');
        $sort = (string) $request->input('sort', '');

        return [
            'q' => $q,
            'tag' => $request->integer('tag') ?: null,
            'meeting' => $request->integer('meeting') ?: null,
            'source' => array_key_exists($source, CrmContact::SOURCES) ? $source : null,
            'did' => array_key_exists($did, self::DID) ? $did : null,
            'sort' => array_key_exists($sort, self::SORTS) ? $sort : 'recent',
        ];
    }

    /**
     * The account's contacts that match, in order.
     *
     * @param  array{q: string, tag: ?int, meeting: ?int, source: ?string, did: ?string, sort: string}  $filters
     * @return Builder<CrmContact>
     */
    public static function query(int $ownerId, array $filters): Builder
    {
        $query = CrmContact::query()->forUser($ownerId);
        if ($filters['q'] !== '') {
            $like = '%'.addcslashes(mb_strtolower($filters['q']), '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereRaw('lower(crm_contacts.email) like ?', [$like])
                ->orWhereRaw('lower(crm_contacts.name) like ?', [$like])
                ->orWhere('crm_contacts.phone', 'like', $like));
        }
        if ($filters['tag']) {
            $query->whereHas('tags', fn (Builder $q) => $q->where('crm_tags.id', $filters['tag']));
        }
        if ($filters['source']) {
            $query->where('crm_contacts.source', $filters['source']);
        }
        $meeting = $filters['meeting'];
        $did = fn (array $kinds) => fn (Builder $q) => $q->whereIn('kind', $kinds)->when($meeting, fn (Builder $q) => $q->where('room_id', $meeting));
        if ($meeting && ! $filters['did']) {
            $query->whereHas('activities', fn (Builder $q) => $q->where('room_id', $meeting));
        }
        match ($filters['did']) {
            'came' => $query->whereHas('activities', $did(['joined'])),
            'noshow' => $query->whereHas('activities', $did(['registered', 'booked']))->whereDoesntHave('activities', $did(['joined'])),
            'clicked' => $query->whereHas('activities', $did(['clicked_product'])),
            'code' => $query->whereHas('activities', $did(['typed_code'])),
            'booked' => $query->whereHas('activities', $did(['booked'])),
            default => null,
        };
        match ($filters['sort']) {
            'newest' => $query->orderByDesc('crm_contacts.created_at')->orderByDesc('crm_contacts.id'),
            'name' => $query->orderByRaw('lower(coalesce(nullif(crm_contacts.name, \'\'), crm_contacts.email))')->orderBy('crm_contacts.id'),
            'email' => $query->orderBy('crm_contacts.email'),
            default => $query->orderByDesc('crm_contacts.last_seen_at')->orderByDesc('crm_contacts.id'),
        };

        return $query;
    }

    /** @param  array<string, mixed>  $filters  whether anything narrows the list */
    public static function narrowed(array $filters): bool
    {
        return $filters['q'] !== '' || $filters['tag'] || $filters['meeting'] || $filters['source'] || $filters['did'];
    }
}

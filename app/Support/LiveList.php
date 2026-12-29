<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * A list that searches and turns its pages in place (Meetings, Webinars, Contacts, Bookings, Certificates, Support, and
 * the admin area's Clients, Subscriptions, Orders, Support tickets, Admins and Audit log).
 * The page's search form and its page links are ordinary GET links that work alone; with the page's script
 * (liveList in resources/js/app.js) each change asks the same address for only the list, sent as the view's
 *
 * @fragment named in the X-Live-List header, and puts it in place.
 *
 *   LiveList::search($request)                     what was typed in the search box (q)
 *   LiveList::matches($text, $search)              whether one of a list's items holds every word of it
 *   LiveList::page($items, 10, 'recent', $request) a page of an already sorted collection, its links keeping the
 *                                                  rest of the address
 *   LiveList::counted($items, 60, 25, 2, $request) a page counted somewhere else (DS AXIS's lists), the same way
 *   LiveList::numbers($paginator)                  the page numbers a pager shows: 1 … 4 5 6 … 12 (null for "…")
 *   LiveList::respond($request, $view, 'rooms')    the whole page, or only its list when the script asked
 */
final class LiveList
{
    public const HEADER = 'X-Live-List';

    /** The longest search kept. */
    public const MAX_SEARCH = 100;

    public static function search(Request $request): string
    {
        $q = $request->query('q');

        return is_string($q) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $q)), 0, self::MAX_SEARCH) : '';
    }

    /**
     * Whether $text holds every word of $search, in any order and case ("" holds everything).
     */
    public static function matches(string $text, string $search): bool
    {
        $text = mb_strtolower($text);
        foreach (preg_split('/\s+/u', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (! str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words of a search for a LIKE on each of $columns: every word must be in one of them. $orAlso adds other
     * places a word may be (a relation's column): fn ($q, string $like) => $q->orWhereHas(...).
     *
     * @param  Builder<Model>|\Illuminate\Database\Query\Builder  $query
     * @param  list<string>  $columns
     */
    public static function whereWords($query, string $search, array $columns, ?callable $orAlso = null): void
    {
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(function ($q) use ($columns, $like, $orAlso) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', $like);
                }
                if ($orAlso) {
                    $orAlso($q, $like);
                }
            });
        }
    }

    /**
     * @template TItem
     *
     * @param  Collection<int, TItem>  $items
     * @return LengthAwarePaginator<int, TItem>
     */
    public static function page(Collection $items, int $perPage, string $pageName, Request $request): LengthAwarePaginator
    {
        $last = max(1, (int) ceil($items->count() / $perPage));
        $page = min($last, max(1, (int) LengthAwarePaginator::resolveCurrentPage($pageName)));

        return (new LengthAwarePaginator($items->forPage($page, $perPage)->values(), $items->count(), $perPage, $page, [
            'path' => $request->url(),
            'pageName' => $pageName,
        ]))->withQueryString();
    }

    /**
     * A page that was cut and counted somewhere else (DS AXIS answers a page of its list and how many there are in
     * all), its links keeping the rest of the address.
     *
     * @template TItem
     *
     * @param  array<int, TItem>  $items
     * @return LengthAwarePaginator<int, TItem>
     */
    public static function counted(array $items, int $total, int $perPage, int $page, Request $request): LengthAwarePaginator
    {
        return (new LengthAwarePaginator(array_values($items), max(0, $total), $perPage, max(1, $page), [
            'path' => $request->url(),
            'pageName' => 'page',
        ]))->withQueryString();
    }

    /**
     * The pages a pager offers: the first, the last, and the ones beside the current one; null where pages are
     * left out. Short lists show every page.
     *
     * @return list<int|null>
     */
    public static function numbers(LengthAwarePaginator $pages): array
    {
        $last = $pages->lastPage();
        $now = $pages->currentPage();
        if ($last <= 7) {
            return range(1, $last);
        }
        $from = max(2, min($now - 1, $last - 4));
        $to = min($last - 1, max($now + 1, 5));
        // a gap of one page shows that page instead of "…"
        $numbers = [1];
        if ($from > 2) {
            $numbers[] = $from === 3 ? 2 : null;
        }
        array_push($numbers, ...range($from, $to));
        if ($to < $last - 1) {
            $numbers[] = $to === $last - 2 ? $last - 1 : null;
        }
        $numbers[] = $last;

        return $numbers;
    }

    /**
     * The page, or only its list (the view's @fragment $fragment) when the page's script asked for that one.
     */
    public static function respond(Request $request, View $view, string $fragment): View|Response
    {
        if ($request->header(self::HEADER) !== $fragment) {
            return $view;
        }

        return response($view->fragment($fragment))
            ->header(self::HEADER, $fragment)
            ->header('Vary', self::HEADER)
            ->header('Cache-Control', 'no-store, private');
    }
}

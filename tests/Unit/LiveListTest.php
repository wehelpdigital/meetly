<?php

namespace Tests\Unit;

use App\Support\LiveList;
use Illuminate\Pagination\LengthAwarePaginator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a list's pager offers (LiveList::numbers) and how a search matches (LiveList::matches).
 */
class LiveListTest extends TestCase
{
    /**
     * @return array<string, array{int, int, list<int|null>}>
     */
    public static function pagers(): array
    {
        return [
            'a short list shows every page' => [7, 4, [1, 2, 3, 4, 5, 6, 7]],
            'at the start' => [12, 1, [1, 2, 3, 4, 5, null, 12]],
            'a gap of one page shows that page' => [12, 4, [1, 2, 3, 4, 5, null, 12]],
            'in the middle' => [12, 6, [1, null, 5, 6, 7, null, 12]],
            'near the end' => [12, 10, [1, null, 8, 9, 10, 11, 12]],
            'at the end' => [12, 12, [1, null, 8, 9, 10, 11, 12]],
        ];
    }

    /**
     * @param  list<int|null>  $expected
     */
    #[DataProvider('pagers')]
    public function test_the_pager_offers_the_first_the_last_and_the_pages_beside_this_one(int $pages, int $now, array $expected): void
    {
        $this->assertSame($expected, LiveList::numbers(new LengthAwarePaginator([], $pages * 10, 10, $now)));
    }

    public function test_a_search_matches_when_every_word_is_there_in_any_order_and_case(): void
    {
        $this->assertTrue(LiveList::matches('Weekly Sales Review', 'review sales'));
        $this->assertTrue(LiveList::matches('Anything', '  '));
        $this->assertFalse(LiveList::matches('Weekly sales review', 'sales kickoff'));
    }
}

<?php

namespace App\Services\Ai;

use App\Models\AiClipRun;
use App\Models\AiCreditLot;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\AiCreditPack;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AI credits: what the AI features cost when they run on LemonJuice's AI.
 *
 *   AI clips   1 credit for each minute of video the AI reads (the same edit read again in
 *              the same month is free)
 *   captions   1 credit for every CLIPS_PER_CREDIT clips written
 *
 * A paid plan gives transcriptionMinutes credits each usage cycle (UsageMeter::cycle); they
 * are used first. Packs bought (AiCreditLot, AiCreditPack's price) are used after them,
 * the one that ends first first, and last until they expire. A run counts once the AI has
 * answered it; its credits from packs are taken then (AiClipRun.bought).
 *
 * Runs on the person's own key or the AI on their computer use no credits (AiConnection),
 * and an admin's have no limit.
 */
final class AiCredits
{
    public const CLIPS_PER_CREDIT = 5;

    public function __construct(private UsageMeter $usage) {}

    /** Credits $clips captions cost. */
    public static function forCaptions(int $clips): int
    {
        return max(1, (int) ceil($clips / self::CLIPS_PER_CREDIT));
    }

    /**
     * The plan's credits for this usage cycle, and when they renew.
     *
     * @return array{cap: int, used: int, left: int, renews: string}
     */
    public function monthly(User $user): array
    {
        [$start, $end] = $this->usage->cycle($user);
        $cap = (int) $user->currentPlan()['transcriptionMinutes'];
        $used = (int) AiClipRun::query()->where('user_id', $user->id)->where('answered', '>', 0)->where('mode', AiConnection::CREDITS)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum(DB::raw('minutes - bought'));

        return ['cap' => $cap, 'used' => $used, 'left' => max(0, $cap - $used), 'renews' => $end->timezone(MeetTime::HOME)->format('F j')];
    }

    /** Credits left in the packs bought. */
    public function bought(User $user): int
    {
        return (int) self::open($user)->sum(DB::raw('credits - used'));
    }

    /**
     * The packs that still have credits, the one that ends first first.
     *
     * @return Collection<int, AiCreditLot>
     */
    public function lots(User $user): Collection
    {
        return self::open($user)->orderBy('expires_at')->orderBy('id')->get();
    }

    /**
     * Everything the pages show: the plan's credits this month, the packs', in all, and whether there is no limit (an admin).
     *
     * @return array{unlimited: bool, cap: int, used: int, month: int, bought: int, left: int, renews: string}
     */
    public function summary(User $user): array
    {
        $month = $this->monthly($user);
        $bought = $this->bought($user);

        return [
            'unlimited' => $user->hasNoLimits(),
            'cap' => $month['cap'],
            'used' => $month['used'],
            'month' => $month['left'],
            'bought' => $bought,
            'left' => $month['left'] + $bought,
            'renews' => $month['renews'],
        ];
    }

    /**
     * How $credits would be paid: from the plan's month first, then from packs (null: not enough).
     *
     * @return array{month: int, bought: int}|null
     */
    public function plan(User $user, int $credits): ?array
    {
        if ($credits <= 0 || $user->hasNoLimits()) {
            return ['month' => 0, 'bought' => 0];
        }
        $month = $this->monthly($user)['left'];
        $fromPacks = max(0, $credits - $month);
        if ($fromPacks > $this->bought($user)) {
            return null;
        }

        return ['month' => $credits - $fromPacks, 'bought' => $fromPacks];
    }

    /** Why $credits can't be used now, in words that say what to do. */
    public function shortBy(User $user, int $credits, string $what): string
    {
        $s = $this->summary($user);

        return $what.' needs '.AiCreditPack::creditsLabel($credits).', and you have '.($s['left'] > 0 ? number_format($s['left']).' left' : 'none left')
            .($s['cap'] > 0 ? ' (your plan’s '.number_format($s['cap']).' come back on '.$s['renews'].')' : '')
            .'. Buy more AI credits, or use your own AI key or the AI on your computer in Settings › AI.';
    }

    /** Adds $credits that last $validDays days. A payment's credits are added once, however often it is applied. */
    public function add(User $user, int $credits, int $validDays, string $source, ?string $title = null, ?string $reference = null): void
    {
        if ($credits <= 0) {
            return;
        }
        $fields = [
            'user_id' => $user->id,
            'credits' => $credits,
            'expires_at' => now()->addDays(max(1, $validDays)),
            'source' => $source,
            'title' => $title !== null ? mb_substr($title, 0, 150) : null,
        ];
        $reference !== null
            ? AiCreditLot::firstOrCreate(['reference' => $reference], $fields)
            : AiCreditLot::create($fields);
    }

    /** Takes up to $credits from the packs, the one that ends first first. Returns how many there were. */
    public function take(User $user, int $credits): int
    {
        if ($credits <= 0) {
            return 0;
        }

        return DB::transaction(function () use ($user, $credits): int {
            $taken = 0;
            foreach (self::open($user)->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get() as $lot) {
                $take = min($lot->left(), $credits - $taken);
                $lot->increment('used', $take);
                $taken += $take;
                if ($taken >= $credits) {
                    break;
                }
            }

            return $taken;
        });
    }

    /** A run the AI has just answered for the first time: its credits from packs are taken now. */
    public function charge(AiClipRun $run): void
    {
        if ($run->bought <= 0 || $run->mode !== AiConnection::CREDITS) {
            return;
        }
        $taken = $this->take($run->user, $run->bought);
        if ($taken < $run->bought) {
            $run->forceFill(['bought' => $taken])->save();
        }
    }

    /** May this user buy AI credits: a plan with the AI features, and credits on sale. */
    public function canBuy(User $user): bool
    {
        return (bool) $user->currentPlan()['aiClips'] && ! $user->hasNoLimits() && ! $user->isSuspended() && AiCreditPack::pricing()['enabled'];
    }

    /** @return Builder<AiCreditLot> */
    private static function open(User $user): Builder
    {
        return AiCreditLot::query()->where('user_id', $user->id)->where('expires_at', '>', now())->whereColumn('used', '<', 'credits');
    }
}

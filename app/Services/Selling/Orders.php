<?php

namespace App\Services\Selling;

use App\Models\LiveComment;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The orders list of live selling (paid plans): everyone who typed a product's code ("mine") in a meeting's
 * chat or in a comment on its Facebook or YouTube live video, one row per person, product and run of the
 * meeting, with how many times they typed it. The seller marks each one paid, shipped or cancelled, keeps a
 * note, and downloads the list (Products › Orders).
 *
 * A product may have a stock count: marking an order paid takes its quantity from the stock (as much as is
 * left), and undoing it (back to new, or cancelled) puts back exactly what it took. The card on the screen
 * then says how many are left, and "Sold out" at zero (meet-products.js).
 */
final class Orders
{
    /** The most one order counts. */
    public const MAX_QUANTITY = 999;

    /** Rows on one page of the list. */
    public const PER_PAGE = 50;

    /** A code typed in the meeting's chat (a webinar's audience too). */
    public function fromChat(MeetRoom $room, MeetParticipant $p, Product $product, string $body, ?MeetRegistration $registration): Order
    {
        $key = $registration ? 'r:'.$registration->id : 'p:'.$p->id;

        return $this->record($room, $product, 'chat', $key, [
            'name' => mb_substr(trim((string) $p->name), 0, 120) ?: 'Guest',
            'email' => $registration && $registration->email ? mb_substr((string) $registration->email, 0, 190) : null,
            'participant_id' => $p->id,
            'registration_id' => $registration?->id,
        ], $body);
    }

    /** A code in a comment on the live video (Facebook or YouTube). */
    public function fromComment(MeetRoom $room, Product $product, LiveComment $comment): Order
    {
        $platform = in_array($comment->platform, ['facebook', 'youtube'], true) ? (string) $comment->platform : 'facebook';
        $author = trim((string) $comment->author) ?: 'Viewer';
        $id = $comment->author_id !== null && $comment->author_id !== '' ? (string) $comment->author_id : null;
        $key = ($platform === 'youtube' ? 'yt:' : 'fb:').($id ?? 'n:'.mb_strtolower($author));
        $profile = $platform === 'youtube' && $id !== null && preg_match('/^UC[A-Za-z0-9_-]{10,40}$/', $id) ? 'https://www.youtube.com/channel/'.$id : null;

        return $this->record($room, $product, $platform, mb_substr($key, 0, 190), [
            'name' => mb_substr($author, 0, 120),
            'profile_url' => $profile,
        ], (string) $comment->body);
    }

    /**
     * The row for this person, product and run: made, or counted once more.
     *
     * @param  array<string, mixed>  $who
     */
    private function record(MeetRoom $room, Product $product, string $source, string $key, array $who, string $body): Order
    {
        $now = now();
        $message = mb_substr(trim($body), 0, 500);
        $order = Order::createOrFirst(
            ['room_id' => $room->id, 'session_id' => (int) $room->sessionId, 'product_id' => $product->id, 'person_key' => $key],
            $who + ['user_id' => $product->user_id, 'source' => $source, 'times' => 1, 'quantity' => 1, 'status' => 'new', 'last_message' => $message, 'first_at' => $now, 'last_at' => $now],
        );
        if (! $order->wasRecentlyCreated) {
            Order::whereKey($order->id)->update(['times' => DB::raw('times + 1'), 'last_at' => $now, 'last_message' => $message, 'name' => $who['name']]);
            $order->refresh();
        }

        return $order;
    }

    // ------------------------------------------------------------------
    // The seller's changes
    // ------------------------------------------------------------------

    /** New, paid, shipped or cancelled: the product's stock follows (taken when paid, put back when undone). */
    public function setStatus(Order $order, string $status): Order
    {
        return DB::transaction(function () use ($order, $status) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $product = Product::withTrashed()->lockForUpdate()->find($order->product_id);
            $held = $order->holdsStock();
            $holds = in_array($status, ['paid', 'shipped'], true);
            if ($held && ! $holds) {
                $this->giveBack($order, $product);
            } elseif (! $held && $holds) {
                $this->take($order, $product, (int) $order->quantity);
            }
            $order->status = $status;
            $order->paid_at = $holds ? ($order->paid_at ?? now()) : null;
            $order->shipped_at = $status === 'shipped' ? ($order->shipped_at ?? now()) : null;
            $order->save();

            return $order;
        });
    }

    /** How many: a paid order takes the difference from the stock (or gives it back). */
    public function setQuantity(Order $order, int $quantity): Order
    {
        $quantity = max(1, min(self::MAX_QUANTITY, $quantity));

        return DB::transaction(function () use ($order, $quantity) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->holdsStock()) {
                $product = Product::withTrashed()->lockForUpdate()->find($order->product_id);
                $this->giveBack($order, $product);
                $this->take($order, $product, $quantity);
            }
            $order->quantity = $quantity;
            $order->save();

            return $order;
        });
    }

    private function take(Order $order, ?Product $product, int $quantity): void
    {
        $taken = $product && $product->stock !== null ? min($quantity, (int) $product->stock) : 0;
        if ($taken > 0) {
            $product->forceFill(['stock' => (int) $product->stock - $taken])->save();
        }
        $order->stock_taken = $taken;
    }

    private function giveBack(Order $order, ?Product $product): void
    {
        if ($product && $product->stock !== null && $order->stock_taken > 0) {
            $product->forceFill(['stock' => (int) $product->stock + $order->stock_taken])->save();
        }
        $order->stock_taken = 0;
    }

    // ------------------------------------------------------------------
    // The list
    // ------------------------------------------------------------------

    /**
     * The seller's orders, newest first, narrowed by the list's filters.
     *
     * @param  array{room?: ?int, product?: ?int, status?: ?string, source?: ?string, q?: ?string}  $filters
     * @return Builder<Order>
     */
    public static function query(User $owner, array $filters): Builder
    {
        $q = trim((string) ($filters['q'] ?? ''));

        return Order::where('user_id', $owner->id)
            ->when($filters['room'] ?? null, fn ($b, $room) => $b->where('room_id', (int) $room))
            ->when($filters['product'] ?? null, fn ($b, $product) => $b->where('product_id', (int) $product))
            ->when(in_array($filters['status'] ?? null, Order::STATUSES, true), fn ($b) => $b->where('status', $filters['status']))
            ->when(in_array($filters['source'] ?? null, Order::SOURCES, true), fn ($b) => $b->where('source', $filters['source']))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('email', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->orderByDesc('last_at')->orderByDesc('id');
    }

    /**
     * One row as the page shows it.
     *
     * @return array<string, mixed>
     */
    public static function toClient(Order $order): array
    {
        $product = $order->relationLoaded('product') ? $order->product : null;
        $room = $order->relationLoaded('room') ? $order->room : null;
        $at = fn ($time) => $time?->copy()->timezone(MeetTime::HOME)->format('M j, g:i A');

        return [
            'id' => (int) $order->id,
            'name' => (string) $order->name,
            'email' => $order->email,
            'profile' => $order->profile_url,
            'source' => (string) $order->source,
            'times' => (int) $order->times,
            'quantity' => (int) $order->quantity,
            'status' => (string) $order->status,
            'note' => $order->note,
            'message' => $order->last_message,
            'first' => $at($order->first_at),
            'last' => $at($order->last_at),
            'product' => $product ? ['id' => (int) $product->id, 'name' => (string) $product->name, 'code' => $product->code, 'price' => $product->price, 'stock' => $product->stock, 'gone' => $product->trashed()] : null,
            'room' => $room ? ['id' => (int) $room->id, 'title' => (string) $room->title] : null,
        ];
    }

    /** A price as written ("₱1,299", "PHP 499.50") as a number, or null when it is not one. */
    public static function amountOf(?string $price): ?float
    {
        $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string) $price));

        return $digits !== '' && is_numeric($digits) ? (float) $digits : null;
    }
}

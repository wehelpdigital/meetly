<?php

namespace App\Services\Selling;

use App\Mail\ProductLinkMail;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Selling in a meeting, webinar or live video (paid plans). A host shows a
 * product on the stage (meet-products.js): everyone in the meeting can click
 * its button, a webinar's audience gets a clickable spot over the video, and
 * a live video on Facebook or YouTube shows its code (the link itself is never
 * written on the screen: people click the button, or type the code).
 *
 * Someone who types a product's code (in the meeting's chat, or in a comment
 * on Facebook or YouTube: App\Services\Streaming\LiveComments) gets its link
 * back: a small card at the side of their meeting page, an e-mail when they
 * registered with one, a private message or reply on the platform.
 *
 * Every click goes through /go/{token} and every code typed is kept
 * (product_events) for the reports: who, when Meetly knows.
 */
final class Products
{
    /** Someone asking for the same product again within this time gets the card, but no second e-mail or count (minutes). */
    public const REPEAT_MINUTES = 30;

    public function __construct(private Orders $orders) {}

    /** A code: 2 to 20 letters and numbers, kept in capitals. */
    public static function normaliseCode(mixed $code): ?string
    {
        if (! is_string($code)) {
            return null;
        }
        $code = strtoupper(trim(ltrim(trim($code), '#')));

        return preg_match('/^[A-Z0-9]{2,20}$/', $code) ? $code : null;
    }

    /** Selling is for paid plans. */
    public static function allowed(?User $owner): bool
    {
        return $owner !== null && $owner->isPaying() && ! $owner->isSuspended();
    }

    /** The owner's product whose code is a word of $text (the first one written), or null. */
    public function byCode(int $ownerId, string $text): ?Product
    {
        if (! preg_match_all('/[\p{L}\p{N}]{2,20}/u', mb_substr($text, 0, 2000), $m)) {
            return null;
        }
        $words = array_values(array_unique(array_map(fn (string $w) => mb_strtoupper($w), array_slice($m[0], 0, 80))));
        $found = Product::where('user_id', $ownerId)->whereNotNull('code')->whereIn('code', $words)->get()->keyBy('code');
        foreach ($words as $word) {
            if ($found->has($word)) {
                return $found->get($word);
            }
        }

        return null;
    }

    /**
     * Someone typed a code in the meeting's chat: the card their page shows (with the link), an e-mail when they
     * registered with one, and the request kept for the reports.
     *
     * @return array{id: int, name: string, price: ?string, oldPrice: ?string, off: ?int, description: ?string, image: ?string, url: string, button: string, code: string}|null
     */
    public function answerChat(MeetRoom $room, MeetParticipant $p, string $body): ?array
    {
        $owner = MeetRooms::owner($room);
        if (! self::allowed($owner)) {
            return null;
        }
        $product = $this->byCode((int) $owner->id, $body);
        if (! $product) {
            return null;
        }
        $registration = $p->registrationId ? MeetRegistration::find($p->registrationId) : null;
        $email = $registration && ! $registration->isCancelled() && $registration->email ? (string) $registration->email : null;
        // every "mine" counts on the orders list, even one typed again
        $this->orders->fromChat($room, $p, $product, $body, $registration && ! $registration->isCancelled() ? $registration : null);

        $again = ProductEvent::where('product_id', $product->id)->where('kind', 'code')->where('participant_id', $p->id)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))->exists();
        if (! $again) {
            ProductEvent::create([
                'product_id' => $product->id,
                'user_id' => $owner->id,
                'room_id' => $room->id,
                'session_id' => $room->sessionId,
                'kind' => 'code',
                'source' => 'chat',
                'participant_id' => $p->id,
                'registration_id' => $registration?->id,
                'name' => mb_substr((string) $p->name, 0, 120),
                'email' => $email,
                'sent' => $email ? 'popup,email' : 'popup',
            ]);
            if ($email) {
                $this->email($room, $product, $registration);
            }
        }

        $client = $product->toClient();

        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'price' => $product->price,
            'oldPrice' => $product->old_price,
            'off' => $client['off'],
            'description' => $product->description,
            'image' => $client['image'],
            'url' => $product->goUrl(['s' => 'popup', 'r' => $room->code, 'p' => $p->peerId]),
            'button' => $client['button'],
            'code' => (string) $product->code,
        ];
    }

    /**
     * A comment on Facebook or YouTube asked for a product: kept for the reports ($sent: how the link went back).
     */
    public function recordComment(Product $product, MeetRoom $room, string $platform, string $author, ?string $sent): void
    {
        ProductEvent::create([
            'product_id' => $product->id,
            'user_id' => $product->user_id,
            'room_id' => $room->id,
            'session_id' => $room->sessionId,
            'kind' => 'code',
            'source' => $platform,
            'name' => mb_substr($author, 0, 120),
            'sent' => $sent,
        ]);
    }

    /** What a reply on Facebook or YouTube says (YouTube's chat takes 200 characters). */
    public static function replyText(Product $product, string $author, MeetRoom $room, string $platform): string
    {
        $url = $product->goUrl(['s' => $platform, 'r' => $room->code]);
        $name = mb_substr(trim($author), 0, 40);
        $what = mb_substr((string) $product->name, 0, 60).($product->price ? ' ('.mb_substr((string) $product->price, 0, 20).')' : '');

        return ($name !== '' ? '@'.$name.' ' : '').'Here’s the link for '.$what.': '.$url;
    }

    /**
     * A click on a product's link: who it was, when the link says so (a meeting's peer, a registration's own
     * token in an e-mail), kept before the browser goes on to the shop.
     */
    public function click(Product $product, Request $request): void
    {
        $source = in_array($request->query('s'), ProductEvent::SOURCES, true) ? (string) $request->query('s') : 'link';
        $room = null;
        $code = MeetRooms::normalizeCode((string) $request->query('r'));
        if ($code) {
            $room = MeetRoom::where('code', $code)->where('usersId', $product->user_id)->first(['id', 'code', 'sessionId', 'usersId']);
        }
        $participant = null;
        $registration = null;
        $peer = $request->query('p');
        if ($room && is_string($peer) && $peer !== '' && strlen($peer) <= 36) {
            $participant = MeetParticipant::where('roomId', $room->id)->where('peerId', $peer)->first(['id', 'name', 'registrationId']);
            $registration = $participant?->registrationId ? MeetRegistration::find($participant->registrationId) : null;
        }
        $token = $request->query('e');
        if (! $registration && $room && is_string($token) && preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            $registration = MeetRegistration::where('roomId', $room->id)->where('token', $token)->first();
        }

        ProductEvent::create([
            'product_id' => $product->id,
            'user_id' => $product->user_id,
            'room_id' => $room?->id,
            'session_id' => $room?->sessionId,
            'kind' => 'click',
            'source' => $source,
            'participant_id' => $participant?->id,
            'registration_id' => $registration?->id,
            'name' => mb_substr((string) ($participant?->name ?? $registration?->name ?? ''), 0, 120) ?: null,
            'email' => $registration?->email,
            'visitor' => hash('sha256', $request->ip().'|'.$request->userAgent().'|'.now()->toDateString().'|'.config('app.key')),
        ]);
    }

    /** The link by e-mail, after the response (never holds the chat up). */
    private function email(MeetRoom $room, Product $product, MeetRegistration $registration): void
    {
        defer(function () use ($room, $product, $registration) {
            try {
                Mail::to($registration->email, $registration->name)->send(new ProductLinkMail($room, $product, $registration));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}

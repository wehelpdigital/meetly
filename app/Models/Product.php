<?php

namespace App\Models;

use App\Services\Media\MediaStorage;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Something an account sells (paid plans): shown on the stage of a meeting,
 * webinar or live video with its picture, price and a link people can click
 * (App\Services\Selling\Products).
 *
 *   code   one per product, in capitals ("SHOES1"): typed in the meeting's chat or in a comment on
 *          Facebook or YouTube, it brings that person the link; freed when the product is deleted
 *   token  its link through Meetly, /go/{token}: every click is counted before it goes on to `link`
 *   stock  how many are left (null: not counted), set by the owner here or with the Studio's − and + while it is
 *          on the screen; the card on the screen says "N left", then "Sold out"
 *   old_price     the price before a discount: struck through next to the price, with a "−20%" badge when
 *                 show_percent (null: no discount)
 *   button_text   the words on its button, which people click instead of seeing the link (null: "Buy now")
 *
 * Deleted products stay (soft deleted) so their clicks still have a name in the reports.
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    /** How many one account may keep. */
    public const MAX_PER_ACCOUNT = 100;

    /** The most a stock count holds. */
    public const MAX_STOCK = 1_000_000;

    /** The words on a product's button when the owner chose none. */
    public const DEFAULT_BUTTON = 'Buy now';

    /** The longest words a button takes. */
    public const MAX_BUTTON = 24;

    protected $fillable = ['user_id', 'name', 'price', 'old_price', 'show_percent', 'description', 'link', 'button_text', 'code', 'stock', 'image_path', 'token', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'stock' => 'integer', 'show_percent' => 'boolean'];
    }

    /** A price as written ("₱1,299", "PHP 499.50") as a number, or null when it is not one. */
    public static function amountOf(?string $price): ?float
    {
        $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string) $price));

        return $digits !== '' && is_numeric($digits) ? (float) $digits : null;
    }

    /** How much it saves, in percent (₱1,599 → ₱1,299: 19), or null without a discount. */
    public function percentOff(): ?int
    {
        $was = self::amountOf($this->old_price);
        $now = self::amountOf($this->price);
        if ($was === null || $now === null || $was <= 0 || $now >= $was) {
            return null;
        }

        return max(1, (int) round(($was - $now) / $was * 100));
    }

    /** The words on its button. */
    public function buttonText(): string
    {
        return trim((string) $this->button_text) !== '' ? (string) $this->button_text : self::DEFAULT_BUTTON;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ProductEvent::class);
    }

    public static function newToken(): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (self::withTrashed()->where('token', $token)->exists());

        return $token;
    }

    /** Its link through Meetly; $from says where the click came from (stage, watch, popup, email, youtube...). */
    public function goUrl(array $from = []): string
    {
        return route('go', ['token' => $this->token] + array_filter($from, fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * What the owner's pages read to show and edit it.
     *
     * off: the "−20%" badge's number (null: no badge); button: the words on its button, buttonText: as the owner typed them
     *
     * @return array{id: int, name: string, price: ?string, oldPrice: ?string, showPercent: bool, off: ?int, description: ?string, link: string, button: string, buttonText: ?string, code: ?string, stock: ?int, image: ?string, url: string, short: string}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'price' => $this->price,
            'oldPrice' => $this->old_price,
            'showPercent' => $this->show_percent !== false,
            'off' => $this->show_percent !== false ? $this->percentOff() : null,
            'description' => $this->description,
            'link' => (string) $this->link,
            'button' => $this->buttonText(),
            'buttonText' => $this->button_text,
            'code' => $this->code,
            'stock' => $this->stock,
            'image' => MediaStorage::assetUrl($this->image_path),
            'url' => $this->goUrl(),
            'short' => preg_replace('#^https?://(www\.)?#', '', $this->goUrl()),
        ];
    }
}

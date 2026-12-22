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
 *   stock  how many are left (null: not counted); orders marked paid take from it (App\Services\Selling\Orders),
 *          and the card on the screen says "N left", then "Sold out"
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

    protected $fillable = ['user_id', 'name', 'price', 'description', 'link', 'code', 'stock', 'image_path', 'token', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'stock' => 'integer'];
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
     * @return array{id: int, name: string, price: ?string, description: ?string, link: string, code: ?string, stock: ?int, image: ?string, url: string, short: string}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'price' => $this->price,
            'description' => $this->description,
            'link' => (string) $this->link,
            'code' => $this->code,
            'stock' => $this->stock,
            'image' => MediaStorage::assetUrl($this->image_path),
            'url' => $this->goUrl(),
            'short' => preg_replace('#^https?://(www\.)?#', '', $this->goUrl()),
        ];
    }
}

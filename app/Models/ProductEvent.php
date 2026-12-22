<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone clicked a product's link, or typed its code (App\Services\Selling\Products).
 *
 *   kind     click | code
 *   source   where: stage (the picture in a meeting), watch (a webinar's audience), popup (the card a code
 *            brought), email, chat (the meeting's chat), youtube | facebook (a comment), page, link (elsewhere)
 *   name, email, participant_id, registration_id   who, when Meetly knows
 *   sent     a code: how the link reached them (popup, email, dm, reply), comma separated
 *   visitor  a click: a daily fingerprint of the browser (no address kept), to count people once
 */
class ProductEvent extends Model
{
    public const UPDATED_AT = null;

    public const SOURCES = ['stage', 'watch', 'popup', 'email', 'chat', 'youtube', 'facebook', 'page', 'link'];

    protected $fillable = [
        'product_id', 'user_id', 'room_id', 'session_id', 'kind', 'source', 'participant_id', 'registration_id', 'name', 'email', 'sent', 'visitor',
    ];

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'room_id' => 'integer',
            'session_id' => 'integer',
            'participant_id' => 'integer',
            'registration_id' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}

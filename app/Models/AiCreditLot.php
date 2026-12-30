<?php

namespace App\Models;

use Database\Factories\AiCreditLotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lot of AI credits: a pack bought, or credits added by support (App\Services\Ai\AiCredits).
 * Used after the plan's own credits for the month, the lot that ends first first.
 *
 *   credits / used   how many it holds, and how many are gone
 *   source           payment | admin
 *   reference        the payment's token: a payment's credits are added once
 */
class AiCreditLot extends Model
{
    /** @use HasFactory<AiCreditLotFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'credits', 'used', 'source', 'title', 'reference', 'expires_at'];

    protected function casts(): array
    {
        return ['credits' => 'integer', 'used' => 'integer', 'expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function left(): int
    {
        return max(0, $this->credits - $this->used);
    }
}

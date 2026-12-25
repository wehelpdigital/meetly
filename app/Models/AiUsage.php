<?php

namespace App\Models;

use Database\Factories\AiUsageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call Meetly made to an AI (App\Services\Ai\AiRouter): provider (claude or
 * gemini), the model that answered, what for (clips.window, clips.pick), its
 * tokens and cost_usd at list prices; ok false when it failed or timed out
 * (its tokens are then unknown, 0). Summed over a cycle of the Claude credits,
 * it is what stops Claude at its budget.
 */
class AiUsage extends Model
{
    /** @use HasFactory<AiUsageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'provider', 'model', 'purpose', 'input_tokens', 'output_tokens', 'cost_usd', 'ok'];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_usd' => 'float',
            'ok' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

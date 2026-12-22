<?php

namespace App\Models;

use Database\Factories\CertificateDesignFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A certificate design, made in the builder (/certificates): the paper and its size in mm, portrait or landscape,
 * and the page (App\Services\Certificates\Certificates::normalize): background, frame, colours, default font and
 * its elements. Certificates already given keep the design as it was (certificates.snapshot), so changing or
 * deleting a design never changes them.
 */
class CertificateDesign extends Model
{
    /** @use HasFactory<CertificateDesignFactory> */
    use HasFactory, SoftDeletes;

    /** How many one account may keep. */
    public const MAX_PER_ACCOUNT = 50;

    protected $fillable = ['user_id', 'name', 'paper', 'orientation', 'width_mm', 'height_mm', 'design'];

    protected function casts(): array
    {
        return [
            'width_mm' => 'float',
            'height_mm' => 'float',
            'design' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class, 'design_id');
    }

    /**
     * The page as the sheet draws it: its size and the design.
     *
     * @return array<string, mixed>
     */
    public function page(): array
    {
        return ['w' => (float) $this->width_mm, 'h' => (float) $this->height_mm] + (array) $this->design;
    }
}

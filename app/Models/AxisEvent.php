<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A DS AXIS event already handled (its id), so a redelivery is not applied twice. */
class AxisEvent extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'type', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}

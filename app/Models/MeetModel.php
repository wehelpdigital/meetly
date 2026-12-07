<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Base of the meeting models (ported from DS AXIS's Meet module): camelCase
 * columns, `usersId` = the owner, `delete_status` active|deleted, and dates
 * serialised as "Y-m-d H:i:s" in Asia/Manila like the module expects.
 */
abstract class MeetModel extends Model
{
    public function scopeActive(Builder $query): Builder
    {
        return $query->where($this->getTable().'.delete_status', 'active');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where($this->getTable().'.usersId', $userId);
    }

    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}

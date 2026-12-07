<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A chunked upload in progress (App\Services\Media\MediaUploads): on the bucket
 * an S3 multipart upload whose parts are listed here, on a local disk a file
 * the chunks are appended to. Each chunk names its index, so a chunk sent twice
 * (a retry after a lost answer) is recognised, not stored twice.
 */
class MeetUpload extends MeetModel
{
    protected $table = 'meet_uploads';

    protected $fillable = [
        'usersId', 'mediaId', 'uploadKey', 'driver', 'path', 's3UploadId', 'parts', 'chunkSize',
        'totalBytes', 'receivedBytes', 'nextPart', 'status', 'expiresAt', 'delete_status',
    ];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
            'mediaId' => 'integer',
            'parts' => 'array',
            'chunkSize' => 'integer',
            'totalBytes' => 'integer',
            'receivedBytes' => 'integer',
            'nextPart' => 'integer',
            'expiresAt' => 'datetime',
        ];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MeetMedia::class, 'mediaId');
    }

    public function totalParts(): int
    {
        return max(1, (int) ceil($this->totalBytes / max(1, $this->chunkSize)));
    }
}

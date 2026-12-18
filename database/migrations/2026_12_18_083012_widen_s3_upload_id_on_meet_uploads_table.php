<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bucket's id for a chunked upload in progress. Amazon S3's ids fit in
 * 255 characters, but Laravel Cloud's buckets (Cloudflare R2) hand out ids of
 * about 260, so every upload was refused before its first byte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_uploads', function (Blueprint $table) {
            $table->text('s3UploadId')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('meet_uploads', function (Blueprint $table) {
            $table->string('s3UploadId', 255)->nullable()->change();
        });
    }
};

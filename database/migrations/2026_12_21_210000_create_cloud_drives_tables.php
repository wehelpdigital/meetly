<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recordings saved to the host's own Google Drive or Dropbox, sent from the
 * host's browser (public/meet-app/js/meet-cloud.js): Meetly never holds the video.
 *
 *   cloud_apps       Meetly's own Google project and Dropbox app (one of each), set up once by an admin
 *   cloud_drives     the one Google Drive or Dropbox an account saves its recordings to
 *   meet_recordings  where its copy went: cloudProvider, cloudStatus (uploading | saved | failed),
 *                    cloudFile (its name there), cloudBytes, cloudUrl, cloudError, cloudSavedAt
 *
 * Secrets and tokens are encrypted (text columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_apps', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->string('client_id', 190);
            $table->text('client_secret');
            $table->timestamps();
        });

        Schema::create('cloud_drives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('client_id', 190);
            $table->text('access_token')->nullable();
            $table->text('refresh_token');
            $table->timestamp('token_expires_at')->nullable();
            $table->string('account_name', 150)->nullable();
            $table->string('account_email', 190)->nullable();
            $table->string('folder_id', 200)->nullable();
            $table->boolean('auto_save')->default(true);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_saved_at')->nullable();
            $table->timestamps();
            $table->index('provider');
        });

        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->string('cloudProvider', 20)->nullable()->after('error');
            $table->string('cloudStatus', 20)->nullable()->after('cloudProvider');
            $table->string('cloudFile', 255)->nullable()->after('cloudStatus');
            $table->unsignedBigInteger('cloudBytes')->nullable()->after('cloudFile');
            $table->string('cloudUrl', 500)->nullable()->after('cloudBytes');
            $table->string('cloudError', 500)->nullable()->after('cloudUrl');
            $table->dateTime('cloudSavedAt')->nullable()->after('cloudError');
        });
    }

    public function down(): void
    {
        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->dropColumn(['cloudProvider', 'cloudStatus', 'cloudFile', 'cloudBytes', 'cloudUrl', 'cloudError', 'cloudSavedAt']);
        });
        Schema::dropIfExists('cloud_drives');
        Schema::dropIfExists('cloud_apps');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings, ported from DS AXIS's Meet module (2026-12-02). Column names keep
 * the Meet module's camelCase style (and `usersId` = the owner's users.id,
 * `delete_status` = active|deleted) so the ported code and its JavaScript
 * read the same fields.
 *
 *   meet_rooms         a meeting room: join code (the link), title, settings,
 *                      engine (p2p mesh | livekit large room) and the live stage ("scene")
 *   meet_sessions      one live run of a room (start/end, peak people, attendee minutes)
 *   meet_participants  one person's visit: name, role, status, secret hash, seconds in the room
 *   meet_signals       WebRTC offers/answers/ICE and events between browsers (short-lived)
 *   meet_messages      the meeting chat
 *   meet_captions      live captions each browser makes of its own speaker
 *   meet_recordings    a recording (video + audio are meet_media) with speakers, transcript, AI notes, edit draft
 *   meet_clips         moments worth a reel (AI or by hand)
 *   meet_media         the owner's library files (recordings, edited copies, clips, uploads)
 *   meet_uploads       chunked uploads in progress (S3 multipart or a local file)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meet_rooms', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('code', 16)->unique();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('mode', 20)->default('meeting'); // meeting | talk
            $table->string('engine', 10)->default('p2p'); // p2p | livekit
            $table->string('passcode', 20)->nullable();
            $table->json('settings')->nullable();
            $table->longText('scene')->nullable();
            $table->unsignedInteger('sceneVersion')->default(0);
            $table->unsignedBigInteger('epochMs')->default(0);
            $table->string('status', 20)->default('idle'); // idle | live | ended
            $table->unsignedBigInteger('sessionId')->nullable();
            $table->dateTime('lockedAt')->nullable();
            $table->dateTime('scheduledAt')->nullable();
            $table->unsignedSmallInteger('durationMinutes')->nullable();
            $table->string('seriesToken', 40)->nullable()->unique();
            $table->dateTime('lastActiveAt')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['usersId', 'delete_status']);
            $table->index(['usersId', 'scheduledAt']);
        });

        Schema::create('meet_sessions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('usersId');
            $table->string('engine', 10)->default('p2p');
            $table->dateTime('startedAt');
            $table->dateTime('endsAt')->nullable(); // the plan's meeting-length cap
            $table->dateTime('endedAt')->nullable();
            $table->unsignedSmallInteger('peakPeople')->default(0);
            $table->unsignedInteger('attendeeSeconds')->default(0);
            $table->timestamps();
            $table->index(['usersId', 'startedAt']);
            $table->index(['roomId', 'endedAt']);
        });

        Schema::create('meet_participants', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('sessionId')->nullable();
            $table->string('engine', 10)->default('p2p');
            $table->string('peerId', 36)->unique();
            $table->string('secretHash', 64);
            $table->unsignedBigInteger('usersId')->nullable();
            $table->string('name', 80);
            $table->string('headline', 120)->nullable();
            $table->string('role', 10)->default('guest'); // host | cohost | guest
            $table->string('status', 10)->default('waiting'); // waiting | in | left | denied | removed
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('userAgent', 255)->nullable();
            $table->dateTime('joinedAt')->nullable();
            $table->dateTime('lastSeenAt')->nullable();
            $table->dateTime('leftAt')->nullable();
            // Seconds actually in the room (kept up to date on every poll): large-room billing.
            $table->unsignedInteger('seconds')->default(0);
            $table->timestamps();
            $table->index(['roomId', 'status', 'lastSeenAt']);
            $table->index(['sessionId', 'engine']);
        });

        Schema::create('meet_signals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->string('fromPeer', 36);
            $table->string('toPeer', 36)->nullable();
            $table->string('kind', 20);
            $table->longText('payload')->nullable();
            $table->dateTime('createdAt', 3)->nullable();
            $table->index(['roomId', 'id']);
            $table->index(['roomId', 'toPeer', 'id']);
            $table->index('createdAt');
        });

        Schema::create('meet_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('participantId')->nullable();
            $table->string('peerId', 36)->nullable();
            $table->string('name', 80);
            $table->text('body');
            $table->string('kind', 10)->default('chat'); // chat | system
            $table->string('uid', 40)->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['roomId', 'id']);
        });

        Schema::create('meet_captions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('participantId')->nullable();
            $table->string('peerId', 36)->nullable();
            $table->string('name', 80);
            $table->text('text');
            $table->unsignedBigInteger('startMs');
            $table->unsignedBigInteger('endMs');
            $table->string('lang', 12)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['roomId', 'startMs']);
        });

        Schema::create('meet_recordings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('usersId');
            $table->string('title', 150);
            $table->string('status', 20)->default('recording'); // recording | saving | uploading | ready | failed
            $table->unsignedBigInteger('startedAtMs')->default(0);
            $table->unsignedBigInteger('durationMs')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('mediaId')->nullable();
            $table->unsignedBigInteger('audioMediaId')->nullable();
            $table->longText('speakers')->nullable();
            $table->longText('layout')->nullable();
            $table->string('transcriptStatus', 20)->default('none'); // none | queued | running | done | failed
            $table->string('transcriptSource', 20)->nullable(); // openai | gemini | captions
            $table->longText('transcript')->nullable();
            $table->text('transcriptError')->nullable();
            // AI transcription used (seconds) and when: the plan's monthly transcription minutes.
            $table->unsignedInteger('transcribedSeconds')->default(0);
            $table->dateTime('transcribedAt')->nullable();
            $table->string('aiStatus', 20)->default('none'); // none | queued | running | done | failed
            $table->text('aiError')->nullable();
            $table->longText('notes')->nullable();
            $table->boolean('isPublic')->default(false);
            $table->string('publicToken', 40)->nullable()->unique();
            $table->longText('edit')->nullable();
            $table->unsignedBigInteger('editedMediaId')->nullable();
            $table->dateTime('editedAt')->nullable();
            $table->boolean('episodeUsesEdit')->default(false);
            $table->text('error')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['usersId', 'delete_status']);
            $table->index(['roomId', 'status']);
            $table->index('transcriptStatus');
            $table->index('aiStatus');
            $table->index(['usersId', 'transcribedAt']);
        });

        Schema::create('meet_clips', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('recordingId');
            $table->unsignedBigInteger('usersId');
            $table->decimal('startSec', 10, 2);
            $table->decimal('endSec', 10, 2);
            $table->string('title', 150)->nullable();
            $table->string('hook', 200)->nullable();
            $table->text('caption')->nullable();
            $table->string('hashtags', 255)->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('reason')->nullable();
            $table->string('source', 10)->default('ai'); // ai | manual
            $table->string('status', 20)->default('idea'); // idea | made
            $table->unsignedBigInteger('mediaId')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['recordingId', 'delete_status']);
        });

        Schema::create('meet_media', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('kind', 10); // video | image | audio
            $table->string('source', 20); // record | upload | export | clip | edit | brand
            $table->string('name', 190);
            $table->string('path', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('sizeBytes')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('durationMs')->nullable();
            $table->string('thumbPath', 255)->nullable();
            $table->string('status', 20)->default('ready'); // uploading | ready | failed
            $table->json('meta')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['usersId', 'kind', 'status']);
            $table->index(['usersId', 'delete_status']);
        });

        Schema::create('meet_uploads', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('mediaId');
            $table->string('uploadKey', 64)->unique();
            $table->string('driver', 10); // s3 | local
            $table->string('path', 255);
            $table->string('s3UploadId', 255)->nullable();
            $table->json('parts')->nullable();
            $table->unsignedInteger('chunkSize');
            $table->unsignedBigInteger('totalBytes');
            $table->unsignedBigInteger('receivedBytes')->default(0);
            $table->unsignedInteger('nextPart')->default(1);
            $table->string('status', 10)->default('open'); // open | done | aborted
            $table->dateTime('expiresAt')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['usersId', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['meet_uploads', 'meet_media', 'meet_clips', 'meet_recordings', 'meet_captions', 'meet_messages', 'meet_signals', 'meet_participants', 'meet_sessions', 'meet_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

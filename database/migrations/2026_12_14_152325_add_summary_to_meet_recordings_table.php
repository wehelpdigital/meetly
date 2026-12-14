<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The recording page's one-click AI summary (Summarize, or "Make an AI
 * summary after it uploads" in the room): its own status next to the
 * transcript's and the highlight clips' (none | queued | running | done |
 * failed), and the reason when it failed. The summary itself is written into
 * `notes` (App\Services\Meet\MeetClipFinder::notes), like the AI notes were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->string('summaryStatus', 20)->default('none')->after('aiError');
            $table->text('summaryError')->nullable()->after('summaryStatus');
            $table->index('summaryStatus');
        });
    }

    public function down(): void
    {
        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->dropIndex(['summaryStatus']);
            $table->dropColumn(['summaryStatus', 'summaryError']);
        });
    }
};

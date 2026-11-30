<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_sessions', function (Blueprint $table) {
            // Only time spent with the assigned track actually playing counts.
            $table->unsignedInteger('verified_seconds')->default(0)->after('elapsed_seconds');
            $table->string('playback_status', 20)->nullable()->after('verified_seconds');
            $table->string('account_hint', 20)->nullable()->after('playback_status');
            $table->json('last_now_playing')->nullable()->after('account_hint');
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->string('playback_status', 20)->nullable();
            $table->string('account_hint', 20)->nullable();
            $table->string('now_playing_title')->nullable();
            $table->string('now_playing_artist')->nullable();
            $table->timestamp('playback_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_sessions', function (Blueprint $table) {
            $table->dropColumn([
                'verified_seconds',
                'playback_status',
                'account_hint',
                'last_now_playing',
            ]);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn([
                'playback_status',
                'account_hint',
                'now_playing_title',
                'now_playing_artist',
                'playback_checked_at',
            ]);
        });
    }
};

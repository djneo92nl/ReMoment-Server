<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a wished song can be listened to before it is bought or ripped (docs/architecture/streaming-discovery.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wanted_tracks', function (Blueprint $table) {
            $table->string('spotify_uri', 64)->nullable();
            $table->timestamp('spotify_checked_at')->nullable(); // last lookup, also when Spotify did not have the song
        });
    }

    public function down(): void
    {
        Schema::table('wanted_tracks', function (Blueprint $table) {
            $table->dropColumn(['spotify_uri', 'spotify_checked_at']);
        });
    }
};

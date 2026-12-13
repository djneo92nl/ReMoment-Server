<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `kind` says what a playlist is: `playlist` or `mood` (a smart playlist that makes itself, docs/architecture/moods.md).
     * `icon` and `color` are free keys the client maps to its own symbol and colour.
     */
    public function up(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->string('kind', 12)->default('playlist')->after('source');
            $table->string('icon', 40)->nullable()->after('kind');
            $table->string('color', 20)->nullable()->after('icon');
        });
    }

    public function down(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->dropColumn(['kind', 'icon', 'color']);
        });
    }
};

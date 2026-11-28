<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How a playlist's cover is made: `mosaic` (its albums' covers, the default), `generated` or `own` (docs/architecture/playlist-covers.md). */
    public function up(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->string('cover_style', 12)->default('mosaic')->after('images');
            // A "new seed" adds to this and so changes the generated cover's hash.
            $table->unsignedSmallInteger('cover_seed')->default(0)->after('cover_style');
        });
    }

    public function down(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->dropColumn(['cover_style', 'cover_seed']);
        });
    }
};

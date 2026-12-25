<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Artists the library lacks, close to what is played (docs/architecture/streaming-discovery.md); refilled every night. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suggested_artists', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_key')->unique(); // Normalizer::artist(name)
            $table->string('mbid', 36)->nullable();
            $table->double('score')->default(0)->index();
            $table->json('seeds'); // names of the played artists it is similar to, strongest first
            $table->string('spotify_id', 64)->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('spotify_checked_at')->nullable(); // last lookup, also when Spotify did not have the artist
            $table->timestamp('dismissed_at')->nullable(); // "not interested"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggested_artists');
    }
};

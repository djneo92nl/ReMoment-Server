<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Library owners (docs/architecture/multi-user.md): whose library, playlists and history these are. Not accounts. */
    public function up(): void
    {
        Schema::create('library_owners', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('slug', 60)->unique();
            $table->string('color', 7)->nullable();
            $table->string('pin_hash')->nullable();          // optional: keeps a child from acting as a parent, nothing more
            $table->boolean('exposed')->default(false);     // visible to other servers; off by default
            $table->boolean('is_house')->default(false);    // the shared owner of what nobody owns
            $table->timestamps();
        });

        Schema::create('owner_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_owner_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();           // sha256 of the token
            $table->string('name', 100)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_tokens');
        Schema::dropIfExists('library_owners');
    }
};

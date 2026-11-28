<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Track `T` is in owner `O`'s library (docs/architecture/multi-user.md): a layer on top of the one catalogue; the files stay shared. */
    public function up(): void
    {
        Schema::create('library_ownerships', function (Blueprint $table) {
            $table->foreignId('library_owner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('track_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['library_owner_id', 'track_id']);
            $table->index('track_id');
        });

        // Whose a scan of this location belongs to; null is the House owner.
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->foreignId('library_owner_id')->nullable()->after('role')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('library_owner_id');
        });
        Schema::dropIfExists('library_ownerships');
    }
};

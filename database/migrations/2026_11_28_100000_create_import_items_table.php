<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The report and the resume point of a library import (docs/architecture/import-and-dlna-server.md). */
    public function up(): void
    {
        Schema::create('import_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('batch')->index();
            $table->string('kind', 16);
            $table->unsignedBigInteger('source_id');
            $table->string('source_key', 255);
            $table->unsignedBigInteger('track_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->string('reason', 64)->nullable();
            $table->string('title', 255)->nullable();
            $table->text('url')->nullable();
            $table->string('filename', 255)->nullable();
            $table->json('item')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'source_id', 'source_key']);
            $table->index(['batch', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_items');
    }
};

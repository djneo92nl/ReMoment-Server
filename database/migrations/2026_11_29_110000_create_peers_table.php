<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Other ReMoment servers this one imports from (docs/architecture/import-and-dlna-server.md, part B). */
    public function up(): void
    {
        Schema::create('peers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('url', 255);
            $table->string('server_id', 64);
            $table->string('status', 12)->default('pending');   // pending (waiting for the other admin) | active | denied | expired
            $table->string('request_id', 40)->nullable();
            $table->text('secret')->nullable();                  // encrypted; the handshake secret until the token is collected
            $table->text('token')->nullable();                   // encrypted admin token of the other server
            $table->unsignedBigInteger('last_cursor')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique('server_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peers');
    }
};

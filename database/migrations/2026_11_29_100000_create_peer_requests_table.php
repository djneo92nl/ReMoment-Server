<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Another ReMoment server asking this one for access to import from it (docs/api/peer-requests.md). */
    public function up(): void
    {
        Schema::create('peer_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 100);
            $table->string('secret_hash', 64);
            $table->string('status', 12)->default('pending');   // pending | approved | denied
            $table->string('requested_ip', 45)->nullable();
            $table->unsignedBigInteger('admin_token_id')->nullable();
            $table->text('token')->nullable();                   // encrypted; handed out once, then cleared
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peer_requests');
    }
};

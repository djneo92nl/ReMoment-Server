<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transitions only (state, listener, errors, address changes, failed or slow commands, alerts): never a heartbeat.
        Schema::create('device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['device_id', 'created_at']);
            $table->index(['device_id', 'kind', 'created_at']);
            $table->index('created_at');
        });

        Schema::table('devices', function (Blueprint $table) {
            // A device that is meant to be off (docs/architecture/devices-pages.md): left out of fleet health, uptime and offline alerts.
            $table->boolean('expected_offline')->default(false)->after('hidden');
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn('expected_offline'));
        Schema::dropIfExists('device_events');
    }
};

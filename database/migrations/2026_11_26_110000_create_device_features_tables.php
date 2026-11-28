<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Features an admin made from the request console (docs/architecture/devices-pages.md, section 6): one device, or every device of a model.
        Schema::create('device_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('model', 191)->nullable();   // device_product_type, when it applies to every device of that model
            $table->string('key', 191);
            $table->json('descriptor');
            $table->timestamps();

            $table->unique(['device_id', 'model', 'key']);
        });

        // Hide, relabel, regroup, re-risk or pin a feature; and the household's "worked on my hardware" mark.
        Schema::create('feature_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('model', 191)->nullable();
            $table->string('key', 191);
            $table->boolean('hidden')->default(false);
            $table->boolean('pinned')->default(false);
            $table->string('label')->nullable();
            $table->string('group')->nullable();
            $table->string('risk', 16)->nullable();
            $table->boolean('household_verified')->default(false);
            $table->timestamps();

            $table->unique(['device_id', 'model', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_overrides');
        Schema::dropIfExists('device_features');
    }
};

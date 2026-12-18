<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Places by name. Most stations have nothing but a name.
        Schema::create('places', function (Blueprint $table): void {
            $table->id();
            $table->string('system', 32);
            $table->string('name', 80);
            $table->string('name_key', 80)->index();
            $table->string('kind', 48);
            $table->timestamps();
            $table->unique(['system', 'name_key']);
        });

        // What a word in one of the game's codes stands for. Without a place it is the star system itself.
        Schema::create('place_codes', function (Blueprint $table): void {
            $table->string('code', 96)->primary();
            $table->string('system', 32);
            $table->string('place', 80)->nullable();
        });

        // Names the game showed to the people who reported kills.
        Schema::create('place_sightings', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 96);
            $table->string('name', 80);
            $table->string('name_key', 80);
            $table->string('system', 32)->nullable();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['code', 'name_key', 'user_id']);
        });

        // For giving stored kills a better name.
        Schema::table('kills', function (Blueprint $table): void {
            $table->index('place_code');
        });
    }

    public function down(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->dropIndex(['place_code']);
        });

        Schema::dropIfExists('place_sightings');
        Schema::dropIfExists('place_codes');
        Schema::dropIfExists('places');
    }
};

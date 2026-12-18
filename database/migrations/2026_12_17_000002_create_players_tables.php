<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->string('spectrum_id', 32)->unique();
            $table->string('name', 128);
            $table->string('icon')->nullable();
            $table->timestamps();
        });

        Schema::create('players', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64);
            $table->string('name_key', 64)->unique();
            $table->string('removed_key', 64)->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('avatar')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('profile_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('player_game_ids', function (Blueprint $table): void {
            $table->id();
            $table->string('environment', 16);
            $table->string('game_id', 24);
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['environment', 'game_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_game_ids');
        Schema::dropIfExists('players');
        Schema::dropIfExists('organizations');
    }
};

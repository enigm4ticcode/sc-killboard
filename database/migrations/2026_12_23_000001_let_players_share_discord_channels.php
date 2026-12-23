<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discord_channels', function (Blueprint $table): void {
            // What the player calls it. Discord does not say what a chosen channel or its server is called.
            $table->string('name', 40)->nullable();
            // The end of the address with which others can have their kills posted there too.
            $table->string('invitation', 32)->nullable()->unique();
        });

        Schema::create('discord_channel_guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discord_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['discord_channel_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discord_channel_guests');
        Schema::table('discord_channels', function (Blueprint $table): void {
            $table->dropUnique(['invitation']);
            $table->dropColumn(['name', 'invitation']);
        });
    }
};

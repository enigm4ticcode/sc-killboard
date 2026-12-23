<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discord_channel_guests', function (Blueprint $table): void {
            // Since when the player who runs the channel wants this one to take it over.
            $table->timestamp('offered_at')->nullable();
        });

        // What tells somebody that a channel they had joined has ended. Theirs to clear.
        Schema::create('ended_channels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            // Who ran it, while they have an account.
            $table->foreignId('owner_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ended_channels');
        Schema::table('discord_channel_guests', function (Blueprint $table): void {
            $table->dropColumn('offered_at');
        });
    }
};

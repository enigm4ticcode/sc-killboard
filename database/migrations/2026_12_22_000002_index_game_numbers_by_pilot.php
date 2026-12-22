<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The numbers of one pilot are looked for with every request of an app, and when a pilot is released, verified or
     * removed. Without this the database reads the whole table each time.
     */
    public function up(): void
    {
        Schema::table('player_game_ids', function (Blueprint $table): void {
            $table->index(['player_id', 'environment']);
        });
    }

    public function down(): void
    {
        Schema::table('player_game_ids', function (Blueprint $table): void {
            $table->dropIndex(['player_id', 'environment']);
        });
    }
};

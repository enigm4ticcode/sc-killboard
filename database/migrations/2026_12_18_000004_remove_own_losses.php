<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A ship the game credits to its own owner is not recorded since 2026-12-17, and nothing looks at the mark for
     * one any more. Any left from before go: they were nobody's kill, and without the mark they would pass for one.
     *
     * The columns themselves stay for one more release. While this one starts, the release before it is still
     * answering and still reads them.
     */
    public function up(): void
    {
        DB::table('kills')->where('is_own_loss', true)->delete();

        Schema::table('kills', function (Blueprint $table): void {
            // The newest kills first, which every feed asks for.
            $table->index(['destroyed_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->dropIndex(['destroyed_at', 'id']);
        });
    }
};

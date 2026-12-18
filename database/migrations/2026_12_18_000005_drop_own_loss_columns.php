<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nothing reads or writes these columns since the release before this one, which is why they go only now: the
     * release that was running while that one started still used them.
     */
    public function up(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->dropIndex(['is_own_loss', 'destroyed_at', 'id']);
            $table->dropColumn('is_own_loss');
        });

        Schema::table('kill_reports', function (Blueprint $table): void {
            $table->dropColumn('is_own_loss');
        });
    }

    public function down(): void
    {
        Schema::table('kill_reports', function (Blueprint $table): void {
            $table->boolean('is_own_loss')->default(false);
        });

        Schema::table('kills', function (Blueprint $table): void {
            $table->boolean('is_own_loss')->default(false);
            $table->index(['is_own_loss', 'destroyed_at', 'id']);
        });
    }
};

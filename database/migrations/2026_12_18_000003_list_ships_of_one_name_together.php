<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The game has several class names for some ships: a paint, a display model, an edition. People know them by
 * one name, so they share one page: every further class name points at the one that stands for them all.
 * ShipCatalog::linkSameNames() fills this, with the ship list at every deploy and after every look at the wiki.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ships', function (Blueprint $table): void {
            $table->foreignId('listed_as_id')->nullable()->constrained('ships')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ships', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('listed_as_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The site shows its own small copies of pilots' pictures and organizations' emblems (App\Services\Pictures).
 * "avatar" and "icon" stay what they were, the address RSI names: the release that still runs while this one is
 * deployed reads and writes them. Only new columns that may be empty, so that it does not notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['players', 'organizations'] as $owners) {
            Schema::table($owners, function (Blueprint $table): void {
                // The name of the copy in the bucket. Two rows with the same picture share one file.
                $table->string('picture_hash', 64)->nullable()->index();
                // The address the copy was made from, or that had no picture the site can use.
                $table->string('picture_source')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['players', 'organizations'] as $owners) {
            Schema::table($owners, function (Blueprint $table): void {
                $table->dropIndex(['picture_hash']);
                $table->dropColumn(['picture_hash', 'picture_source']);
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Unconfirmed kills are held to the limits of App\Services\Kills\Standings too. What is found about one goes into
     * a column of its own and not into "standing": the release that still runs while this one starts reads every
     * standing but "unconfirmed" as "both sides sent it". It does not know the new column, so it cannot stumble over
     * it, and whatever it writes in "standing" meanwhile means what it always did (Kill::isSuspicious()).
     *
     * The kills that are stored already are not judged again.
     */
    public function up(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->string('suspicion', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->dropColumn('suspicion');
        });
    }
};

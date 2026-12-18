<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A kill counts once the killer's app and the victim's app have both sent it, from two accounts. Every report now
     * remembers whose ship it says was destroyed, so that agreement can be worked out from the reports alone. Kills
     * that both sides sent before count from the start; the limits of App\Services\Kills\Standings apply to what
     * comes after.
     */
    public function up(): void
    {
        Schema::table('kill_reports', function (Blueprint $table): void {
            // Empty in a report from before, which says what its kill said then.
            $table->string('victim_game_id', 24)->nullable();
        });

        Schema::table('kills', function (Blueprint $table): void {
            $table->string('standing', 16)->default('unconfirmed');
            $table->index(['standing', 'destroyed_at', 'id']);
        });

        DB::table('kill_reports')->update([
            'victim_game_id' => DB::raw('(select victim_game_id from kills where kills.id = kill_reports.kill_id)'),
        ]);

        $account = fn (string $report): string => "coalesce(cast({$report}.user_id as varchar(36)), cast({$report}.former_account as varchar(36)), '')";

        DB::table('kills')
            ->whereExists(fn (Builder $reports) => $reports
                ->selectRaw('1')
                ->from('kill_reports as from_killer')
                ->join('kill_reports as from_victim', 'from_victim.kill_id', '=', 'from_killer.kill_id')
                ->whereColumn('from_killer.kill_id', 'kills.id')
                ->where('from_killer.role', 'killer')
                ->where('from_victim.role', 'victim')
                ->whereColumn('from_killer.killer_id', 'kills.killer_id')
                ->whereColumn('from_victim.killer_id', 'kills.killer_id')
                ->whereRaw("{$account('from_killer')} <> {$account('from_victim')}"))
            ->update(['standing' => 'counted']);
    }

    public function down(): void
    {
        Schema::table('kills', function (Blueprint $table): void {
            $table->dropIndex(['standing', 'destroyed_at', 'id']);
            $table->dropColumn('standing');
        });

        Schema::table('kill_reports', function (Blueprint $table): void {
            $table->dropColumn('victim_game_id');
        });
    }
};

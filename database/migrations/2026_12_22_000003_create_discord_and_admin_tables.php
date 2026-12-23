<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // What this person may do on the admin pages, or null for everybody else (App\Enums\AdminRole).
            $table->string('admin_role', 16)->nullable()->index();
            // The end of the ban that began at "banned_at", or null when it has none.
            $table->timestamp('banned_until')->nullable();
            // Its owner has deleted this account, and what is left of it keeps a ban in place (AccountRemoval).
            $table->timestamp('closed_at')->nullable()->index();
        });

        // What a ban holds, past and present (App\Models\Ban). No foreign keys: a row outlives what it is about.
        Schema::create('bans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('person', 64)->index();
            $table->unsignedBigInteger('player_id')->nullable()->index();
            $table->boolean('is_proven')->default(false);
            // Somebody else has shown since that the pilot is theirs.
            $table->boolean('is_taken_over')->default(false);
            $table->string('environment', 16)->nullable();
            $table->string('game_id', 24)->nullable()->index();
            $table->timestamp('began_at');
            $table->timestamp('ends_at')->nullable()->index();
        });

        // Bans from before had no end, and had given the pilots back.
        foreach (DB::table('users')->whereNotNull('banned_at')->get(['id', 'discord_id', 'banned_at']) as $user) {
            DB::table('bans')->insert([
                'user_id' => $user->id,
                'person' => hash_hmac('sha256', (string) $user->discord_id, (string) config('app.key')),
                'began_at' => $user->banned_at,
            ]);
        }

        // Channels in Discord the site posts to. Without a user it is a channel of the site's own.
        Schema::create('discord_channels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->string('purpose', 16);
            $table->string('webhook_id', 32)->unique();
            $table->text('token');
            $table->boolean('is_ours');
            $table->string('guild_id', 32)->nullable();
            $table->string('channel_id', 32)->nullable();
            $table->string('locale', 8);
            // Why nothing is posted there any more, until somebody chooses the channel again.
            $table->string('failure')->nullable();
            // The last entry of the log that was posted, for the channel that gets the log.
            $table->unsignedBigInteger('last_entry_id')->nullable();
            $table->timestamps();
        });

        Schema::create('feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->text('text');
            $table->string('page')->nullable();
            $table->string('browser')->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('thread_id', 32)->nullable();
            $table->timestamp('posted_at')->nullable()->index();
            $table->timestamps();
        });

        // Numbers of accounts and no foreign keys: an entry stays when the account is gone, and then leads to nobody.
        Schema::create('audit_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('action', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable()->index();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        // The version before this one takes every ban for one without an end.
        DB::table('users')->where('banned_until', '<=', now())->update(['banned_at' => null]);

        Schema::dropIfExists('audit_entries');
        Schema::dropIfExists('feedback');
        Schema::dropIfExists('discord_channels');
        Schema::dropIfExists('bans');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['admin_role']);
            $table->dropIndex(['closed_at']);
            $table->dropColumn(['admin_role', 'banned_until', 'closed_at']);
        });
    }
};

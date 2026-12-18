<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kills', function (Blueprint $table): void {
            $table->id();
            $table->string('environment', 16);
            $table->string('vehicle_id', 24);
            $table->timestamp('destroyed_at', 3);
            $table->foreignId('ship_id')->constrained();
            $table->foreignId('killer_id')->nullable()->constrained('players')->nullOnDelete();
            $table->foreignId('killer_ship_id')->nullable()->constrained('ships')->nullOnDelete();
            $table->foreignId('victim_id')->nullable()->constrained('players')->nullOnDelete();
            $table->string('victim_game_id', 24);
            $table->boolean('is_own_loss')->default(false);
            $table->string('reason', 32);
            $table->string('system', 32)->nullable();
            $table->string('place', 80)->nullable();
            $table->string('place_code', 96)->nullable();
            $table->string('place_source', 12)->nullable();
            $table->string('game_version', 32)->nullable();
            $table->unsignedSmallInteger('reports_count')->default(1);
            // Like destroyed_at: Postgres rounds to the next second otherwise, and KillIngestor compares these.
            $table->timestamps(3);

            $table->index(['environment', 'vehicle_id']);
            $table->index(['is_own_loss', 'destroyed_at', 'id']);
            $table->index(['killer_id', 'destroyed_at']);
            $table->index(['victim_id', 'destroyed_at']);
            $table->index(['environment', 'victim_game_id']);
            $table->index(['ship_id', 'destroyed_at']);
            $table->index(['killer_ship_id', 'destroyed_at']);
            $table->index(['system', 'destroyed_at']);
            $table->index(['system', 'place', 'destroyed_at']);
        });

        Schema::create('kill_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Holds the reports of a deleted account together.
            $table->uuid('former_account')->nullable()->index();
            $table->string('role', 12);
            $table->string('key', 64);
            $table->foreignId('killer_id')->nullable()->constrained('players')->nullOnDelete();
            $table->boolean('is_own_loss')->default(false);
            $table->boolean('is_trusted')->default(false);
            $table->json('payload');
            $table->timestamps();
            $table->unique(['user_id', 'key']);
            $table->unique(['kill_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
            $table->index('killer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kill_reports');
        Schema::dropIfExists('kills');
    }
};

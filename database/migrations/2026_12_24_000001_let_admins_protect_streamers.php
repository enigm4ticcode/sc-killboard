<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whose kills appear later, by how much, and until when (App\Models\Protection).
        Schema::create('protections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('delay', 8);
            $table->timestamp('ends_at')->index();
        });

        // What is to be done when a kill is no longer held (App\Models\HeldKill).
        Schema::create('held_kills', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kill_id')->unique()->constrained()->cascadeOnDelete();
            // Whose channels in Discord it is news for, or null.
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_kills');
        Schema::dropIfExists('protections');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_links', function (Blueprint $table): void {
            $table->id();
            $table->string('device_code_hash', 64)->unique();
            $table->string('user_code', 16)->unique();
            $table->string('device_name', 64);
            $table->string('app_version', 32)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_links');
    }
};

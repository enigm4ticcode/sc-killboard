<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ships', function (Blueprint $table): void {
            $table->id();
            $table->string('class_name', 96)->unique();
            $table->string('name', 96);
            $table->string('manufacturer_code', 12)->nullable();
            $table->string('manufacturer_name', 64)->nullable();
            $table->string('kind', 12)->default('ship');
            $table->decimal('length', 7, 2)->nullable();
            $table->decimal('beam', 7, 2)->nullable();
            $table->foreignId('base_ship_id')->nullable()->constrained('ships')->nullOnDelete();
            $table->string('image_source_url', 500)->nullable();
            $table->string('image_hash', 64)->nullable();
            $table->timestamp('image_checked_at')->nullable();
            $table->timestamp('details_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ship_images', function (Blueprint $table): void {
            $table->id();
            $table->string('hash', 64);
            $table->string('size', 8);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->longText('contents');
            $table->timestamp('created_at')->nullable();
            $table->unique(['hash', 'size']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ship_images');
        Schema::dropIfExists('ships');
    }
};

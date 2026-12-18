<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app makes a key pair on the PC when it is connected and signs its requests with it. The public half
     * comes with the request to connect and stays with the token, so a token alone is no longer enough.
     */
    public function up(): void
    {
        Schema::table('app_links', function (Blueprint $table): void {
            $table->string('public_key', 44)->nullable();
        });

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            // Empty for a PC that was connected by a version of the app from before requests were signed.
            $table->string('public_key', 44)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('public_key');
        });

        Schema::table('app_links', function (Blueprint $table): void {
            $table->dropColumn('public_key');
        });
    }
};

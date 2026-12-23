<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The proof that somebody agreed to the terms of use. A row is never changed, except that it learns when the
        // account was deleted (App\Services\Terms).
        Schema::create('terms_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
            // The same for everybody with the same account at Discord, and it does not show which (User::limitKey).
            $table->string('account_code', 64)->index();
            // The date of the terms, as in config/killboard.php.
            $table->string('version', 10);
            // "site" or "app", and for the app which version of it.
            $table->string('given_in', 10);
            $table->string('app_version', 32)->nullable();
            // The language they read them in.
            $table->string('locale', 10);
            $table->timestamp('agreed_at');
            $table->timestamp('account_deleted_at')->nullable()->index();
        });

        Schema::table('users', function (Blueprint $table): void {
            // The newest terms this account agreed to, so that no page has to look in the table above.
            $table->string('terms_version', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('terms_version');
        });
        Schema::dropIfExists('terms_agreements');
    }
};

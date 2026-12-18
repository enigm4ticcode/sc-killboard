<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The lookup also finds a name that is close to what somebody typed, such as "Carrack" for "carack". Postgres does
 * that with groups of three letters (pg_trgm). The same indexes serve the lookup for names that contain the text.
 * Other databases have nothing like it: there the lookup only finds names that contain the text.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('create extension if not exists pg_trgm');
        DB::statement('create index players_name_key_close on players using gin (name_key gin_trgm_ops)');
        DB::statement('create index organizations_name_close on organizations using gin (lower(name) gin_trgm_ops)');
        DB::statement('create index organizations_spectrum_id_close on organizations using gin (lower(spectrum_id) gin_trgm_ops)');
        DB::statement('create index ships_name_close on ships using gin (lower(name) gin_trgm_ops)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('drop index if exists players_name_key_close');
        DB::statement('drop index if exists organizations_name_close');
        DB::statement('drop index if exists organizations_spectrum_id_close');
        DB::statement('drop index if exists ships_name_close');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Storage for the standard connection, the choice of payment proof and the search for missing payments. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared((string) file_get_contents(database_path('schema/standard.sql')));
    }

    public function down(): void
    {
        throw new RuntimeException('The financial schema is never rolled back; restore a backup instead.');
    }
};

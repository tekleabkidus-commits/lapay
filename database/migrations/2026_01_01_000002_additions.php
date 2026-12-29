<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Storage the documents require but did not define, plus the tables for the owner decisions. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared((string) file_get_contents(database_path('schema/additions.sql')));
    }

    public function down(): void
    {
        throw new RuntimeException('The financial schema is never rolled back; restore a backup instead.');
    }
};

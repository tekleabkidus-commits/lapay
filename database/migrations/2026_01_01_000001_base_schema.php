<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The documented physical schema, loaded byte for byte. Everything the documents left without storage is in the next migration. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared((string) file_get_contents(database_path('schema/schema.sql')));
    }

    public function down(): void
    {
        throw new RuntimeException('The financial schema is never rolled back; restore a backup instead.');
    }
};

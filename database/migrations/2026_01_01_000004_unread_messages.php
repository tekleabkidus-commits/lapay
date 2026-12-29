<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Every screen of an agent or staff member asks how many messages are unread. That must not get slower as old messages pile up. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX IF NOT EXISTS ix_in_app_unread ON in_app_notifications (recipient_realm, recipient_id) WHERE read_at IS NULL');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX IF EXISTS ix_in_app_unread');
    }
};

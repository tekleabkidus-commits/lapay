<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two questions that must not get slower as history piles up: how many messages are unread (every screen of an agent or staff member),
 * and when an agent got the last withdrawal (every time an agent is chosen).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX IF NOT EXISTS ix_in_app_unread ON in_app_notifications (recipient_realm, recipient_id) WHERE read_at IS NULL');
        DB::unprepared('CREATE INDEX IF NOT EXISTS ix_withdrawal_assign_agent_time ON withdrawal_assignments (tenant_id, agent_id, assigned_at)');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX IF EXISTS ix_in_app_unread, ix_withdrawal_assign_agent_time');
    }
};

<?php

declare(strict_types=1);

namespace App\Modules\Ops;

use App\Kernel\Tenancy\Ctx;
use App\Modules\Files\Files;
use App\Modules\Files\Scanner;
use Illuminate\Support\Facades\DB;

/** Removes only what has no value any more. Money, audit and transactions are never deleted. */
final class Cleanup
{
    public function hourly(): void
    {
        DB::table('idempotency_records')->whereRaw("expires_at < now() - interval '1 hour'")->delete();
        DB::table('user_sessions')->whereRaw("expires_at < now() - interval '30 days'")->delete();
        foreach (DB::select("SELECT id, tenant_id FROM files WHERE status = 'PENDING' AND created_at < now() - interval '2 minutes' AND scan_attempts < 20 LIMIT 100") as $f) {
            try {
                Ctx::as((int) $f->tenant_id, static fn () => app(Scanner::class)->scan((int) $f->id));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function nightly(): void
    {
        DB::table('outbox_messages')->where('status', 'PUBLISHED')->whereRaw("published_at < now() - interval '14 days'")->delete();
        DB::select("SELECT purge_manual_deposit_drafts(interval '7 days')");
        foreach (DB::select("SELECT e.id, e.tenant_id, f.id AS file_id, f.object_key FROM export_jobs e JOIN files f ON f.id = e.file_id WHERE e.status = 'READY' AND e.expires_at < now() LIMIT 500") as $e) {
            Files::disk()->delete($e->object_key);
            DB::table('files')->where('id', $e->file_id)->update(['status' => 'PURGED']);
            DB::table('export_jobs')->where('id', $e->id)->update(['status' => 'EXPIRED']);
        }
        DB::connection('pgsql_owner')->statement("DELETE FROM api_logs WHERE occurred_at < now() - interval '90 days'");
        DB::table('in_app_notifications')->whereRaw("created_at < now() - interval '90 days'")->delete();
    }
}

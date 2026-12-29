<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Features\Features;
use Illuminate\Support\Facades\DB;

/** Turns events into messages on the screen, on the phone and in Telegram. A failure here never touches money. */
final class Notifier implements EventHandler
{
    public function handle(Event $event): void
    {
        if (Ctx::tenantOrNull() === null) {
            return;
        }
        $m = Messages::agent($event);
        $agentId = $m === null ? null : Subject::agentId($event);
        if ($m !== null && $agentId !== null) {
            $this->toAgent($agentId, $m, $event);
        }
        $s = Messages::staff($event);
        if ($s !== null) {
            foreach ($this->staffWith($s['permission']) as $userId) {
                if (Preferences::on('TENANT', $userId, $s['type'], 'IN_APP')) {
                    $this->inApp('TENANT', $userId, $s, Messages::STAFF[$s['type']][2], $event->id);
                }
            }
        }
    }

    /** @param array{type: string, title: string, body: string, link: string} $m */
    private function toAgent(int $agentId, array $m, Event $event): void
    {
        [, $critical] = Messages::AGENT[$m['type']];
        if ($critical || Preferences::on('AGENT', $agentId, $m['type'], 'IN_APP')) {
            if (! $this->inApp('AGENT', $agentId, $m, $critical ? 'ACTION' : 'INFO', $event->id)) {
                return;
            }
        }
        if (Preferences::on('AGENT', $agentId, $m['type'], 'PUSH')) {
            foreach (T::q('push_subscriptions')->where('agent_id', $agentId)->pluck('id') as $id) {
                SendPush::dispatch(Ctx::tenant(), (int) $id, $m, $event->id)->onQueue('notifications');
            }
        }
        if (Preferences::on('AGENT', $agentId, $m['type'], 'TELEGRAM') && Features::on('telegram_notifications')) {
            foreach (T::q('agent_telegram_connections')->where('agent_id', $agentId)->whereNull('disconnected_at')->pluck('telegram_numeric_id') as $chat) {
                SendTelegram::dispatch(Ctx::tenant(), $agentId, (int) $chat, $m, $event->id)->onQueue('notifications');
            }
        }
    }

    /** @param array{type: string, title: string, body: string, link: string} $m */
    private function inApp(string $realm, int $id, array $m, string $severity, string $eventId): bool
    {
        return DB::affectingStatement('INSERT INTO in_app_notifications (tenant_id, recipient_realm, recipient_id, type, severity, title, body, link, event_id) VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
            [Ctx::tenant(), $realm, $id, $m['type'], $severity, $m['title'], $m['body'], $m['link'], $eventId]) === 1;
    }

    /** @return list<int> */
    private function staffWith(?string $permission): array
    {
        $rows = DB::select("SELECT DISTINCT u.id FROM tenant_users u JOIN user_roles ur ON ur.user_realm = 'TENANT' AND ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id
            JOIN permissions p ON p.id = rp.permission_id WHERE u.tenant_id = ? AND u.status = 'ACTIVE' AND (?::text IS NULL OR p.key = ?)
            UNION SELECT o.user_id FROM user_permission_overrides o JOIN permissions p ON p.id = o.permission_id JOIN tenant_users u ON u.id = o.user_id WHERE o.user_realm = 'TENANT' AND u.tenant_id = ? AND o.effect = 'ALLOW' AND p.key = ?",
            [Ctx::tenant(), $permission, $permission, Ctx::tenant(), $permission]);

        return array_map(static fn (object $r): int => (int) $r->id, $rows);
    }
}

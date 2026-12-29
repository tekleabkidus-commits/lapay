<?php

declare(strict_types=1);

namespace App\Modules\Fraud;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Events\Outbox;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Writes signals: at once for single events, every hour for patterns. Reads money tables, never changes them. */
final class Watch implements EventHandler
{
    public function handle(Event $event): void
    {
        if (Ctx::tenantOrNull() === null) {
            return; // Changes among Lala Pay's own people; the audit trail has them.
        }
        if ($event->type === 'registry.duplicate_rejected' || $event->type === 'registry.reference_reused') {
            [$type, $id] = $this->person($event->resourceType, $event->resourceId);
            $this->signal('S1', $type, $id, ['what' => $event->type, 'resource' => $event->resourceType, 'resource_id' => $event->resourceId]);
        } elseif ($event->type === 'permissions.changed') {
            $this->signal('S16', 'STAFF', (int) ($event->payload['user_id'] ?? $event->resourceId), $event->payload);
        } elseif (in_array($event->type, ['deposit.payment_submitted', 'manual_deposit.pending', 'withdrawal.payout_claimed'], true)) {
            $this->otherCompanies($event);
        }
    }

    /** The same bank reference at two companies. Neither company learns the other's name. */
    private function otherCompanies(Event $event): void
    {
        $usage = match ($event->resourceType) {
            'DEPOSIT' => 'DEPOSIT_SUBMISSION', 'WITHDRAWAL' => 'WITHDRAWAL_PAYOUT', default => 'MANUAL_DEPOSIT'
        };
        $ref = T::q('external_transaction_refs')->where(['usage_type' => $usage, 'source_id' => $event->resourceId])->orderByDesc('id')->first();
        if ($ref === null) {
            return;
        }
        $code = DB::table('tenant_payment_methods as m')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')->where('m.id', (int) substr($ref->scope_key, 7))->value('c.code');
        $elsewhere = DB::selectOne("SELECT count(*) AS n FROM external_transaction_refs r JOIN tenant_payment_methods m ON m.id = split_part(split_part(r.scope_key, ':', 2), '#', 1)::bigint JOIN payment_methods_catalog c ON c.id = m.catalog_id
            WHERE r.ref_token = ? AND r.tenant_id <> ? AND c.code = ? AND r.created_at > now() - interval '30 days'", [$ref->ref_token, Ctx::tenant(), $code])->n;
        if ($elsewhere > 0) {
            [$type, $id] = $this->person($event->resourceType, $event->resourceId);
            $this->signal('S2', $type, $id, ['resource' => $event->resourceType, 'resource_id' => $event->resourceId, 'other_companies' => (int) $elsewhere]);
        }
    }

    public function scan(): int
    {
        $n = 0;
        foreach (Rules::ALL as $key => $rule) {
            $row = $this->rule($key);
            if ($rule['sql'] === null || ! $row->active) {
                continue;
            }
            $config = array_merge($rule['config'], T::json($row->config));
            [$sql, $bind] = $this->bind($rule['sql'], ['t' => Ctx::tenant()] + $config);
            foreach (DB::select($sql, $bind) as $hit) {
                $facts = (array) $hit;
                unset($facts['subject_type'], $facts['subject_id']);
                $n += $this->signal($key, $hit->subject_type, (int) $hit->subject_id, $facts + ['rule' => $config], true) ? 1 : 0;
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $evidence */
    public function signal(string $key, string $type, int $subjectId, array $evidence, bool $oncePerDay = false): bool
    {
        $rule = $this->rule($key);
        if (! $rule->active || $subjectId === 0) {
            return false;
        }
        if ($oncePerDay && T::q('fraud_signals')->where(['rule_key' => $key, 'subject_type' => $type, 'subject_id' => $subjectId])->whereRaw("occurred_at > now() - interval '24 hours'")->exists()) {
            return false;
        }
        Tx::run(static function () use ($rule, $key, $type, $subjectId, $evidence): void {
            $id = T::insert('fraud_signals', ['rule_key' => $key, 'rule_version' => $rule->version, 'subject_type' => $type, 'subject_id' => $subjectId, 'severity' => $rule->severity_default, 'evidence' => $evidence]);
            Outbox::emit('fraud.signal_raised', 'FRAUD_SIGNAL', $id, ['rule' => $key, 'severity' => $rule->severity_default]);
        });

        return true;
    }

    /** The company's own version of a rule, else the platform's. */
    public function rule(string $key): object
    {
        return DB::selectOne('SELECT * FROM fraud_rules WHERE rule_key = ? AND (tenant_id = ? OR tenant_id IS NULL) ORDER BY tenant_id NULLS LAST LIMIT 1', [$key, Ctx::tenant()]) ?? throw new \LogicException("Fraud rule $key missing.");
    }

    /**
     * Named values may repeat; PostgreSQL wants each one once more.
     *
     * @param  array<string, mixed>  $values
     * @return array{string, list<mixed>}
     */
    private function bind(string $sql, array $values): array
    {
        $bind = [];
        $sql = (string) preg_replace_callback('/(?<!:):([a-z_]+)/', static function (array $m) use ($values, &$bind): string {
            $v = $values[$m[1]] ?? throw new \LogicException("Rule value $m[1] missing.");
            $bind[] = $v;

            return $m[1] === 't' ? '?::bigint' : (is_int($v) || ctype_digit((string) $v) ? '?::int' : '?::numeric');
        }, $sql);

        return [$sql, $bind];
    }

    /** @return array{string, int} */
    private function person(string $resourceType, int $id): array
    {
        $agent = match ($resourceType) {
            'WITHDRAWAL' => T::q('withdrawal_assignments')->where('withdrawal_id', $id)->orderByDesc('id')->value('agent_id'),
            'MANUAL_DEPOSIT' => T::q('manual_deposits')->where('id', $id)->value('agent_id'),
            default => null,
        };

        return $agent !== null ? ['AGENT', (int) $agent] : ['PLAYER', (int) T::q('deposit_requests')->where('id', $id)->value('player_ref_id')];
    }
}

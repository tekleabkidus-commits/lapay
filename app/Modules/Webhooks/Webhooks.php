<?php

declare(strict_types=1);

namespace App\Modules\Webhooks;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\SecretStore;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Features\Features;
use App\Modules\Views\ProviderView;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Signed messages to the betting site. They only inform; the feed and the statement are the truth. */
final class Webhooks implements EventHandler
{
    /** our event => the name the betting site knows */
    public const MAP = [
        'deposit.assigned' => 'deposit.awaiting_payment', 'deposit.payment_submitted' => 'deposit.payment_submitted', 'deposit.confirmed' => 'deposit.confirmed',
        'deposit.payment_not_found' => 'deposit.payment_not_found', 'deposit.expired' => 'deposit.expired', 'deposit.failed' => 'deposit.failed', 'deposit.no_agent_available' => 'deposit.failed',
        'deposit.provider_reversal_reported' => 'deposit.provider_reversal_reported', 'deposit.provider_reversal_resolved' => 'deposit.provider_reversal_reported',
        'withdrawal.processing' => 'withdrawal.processing', 'withdrawal.confirmed' => 'withdrawal.confirmed', 'withdrawal.cancelled' => 'withdrawal.cancelled',
        'withdrawal.hold_failed' => 'withdrawal.failed', 'withdrawal.exception_resolved' => 'withdrawal.exception_resolved',
    ];

    private const RETRY_AFTER = [60, 300, 1800, 7200, 21600];

    public function __construct(private SecretStore $secrets) {}

    public function handle(Event $event): void
    {
        $name = self::MAP[$event->type] ?? null;
        if ($name === null || ! Features::on('outbound_webhooks') || ! T::q('webhook_endpoints')->where('active', true)->exists()) {
            return;
        }
        $kind = str_starts_with($event->type, 'deposit.') ? 'DEPOSIT' : 'WITHDRAWAL';
        $x = ProviderView::query($kind)->where('x.id', $event->resourceId)->first();
        if ($x === null) {
            return;
        }
        $endpoints = T::q('webhook_endpoints')->where(['integration_id' => $x->integration_id, 'active' => true])->get()
            ->filter(static fn (object $e): bool => ($t = T::json($e->event_types)) === [] || in_array($name, $t, true));
        if ($endpoints->isEmpty()) {
            return;
        }
        $payload = ProviderView::status($x);
        if ($name === 'deposit.provider_reversal_reported') {
            $payload['provider_reversal_status'] = $x->provider_reversal_status;
        }
        $body = json_encode(['event_id' => $event->id, 'event_type' => $name, 'occurred_at' => Ref::iso($event->occurredAt), 'resource_type' => $kind, 'resource_ref' => $x->reference, 'resource_version' => $event->version ?? (int) $x->version]
            + ($kind === 'WITHDRAWAL' ? ['provider_finality' => $payload['provider_finality']] : []) + ['payload' => $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        DB::insert('INSERT INTO webhook_events (event_id, tenant_id, integration_id, event_type, resource_ref, body) VALUES (?,?,?,?,?,?) ON CONFLICT (event_id) DO NOTHING', [$event->id, Ctx::tenant(), $x->integration_id, $name, $x->reference, $body]);
        // Test triggers: .61 sends everything twice, .62 lets an early message arrive late.
        $cents = T::find('tenant_provider_integrations', (int) $x->integration_id)->environment === 'SANDBOX' ? substr((string) $x->requested_amount, -2) : '';
        foreach ($endpoints as $e) {
            $this->plan((int) $e->id, $event->id, $body, $cents === '62' && $name === 'deposit.payment_submitted' ? 45 : 0);
            if ($cents === '61') {
                $this->plan((int) $e->id, $event->id, $body, 5);
            }
        }
    }

    public function plan(int $endpointId, string $eventId, string $body, int $delay = 0): void
    {
        $id = DB::selectOne('INSERT INTO webhook_deliveries (tenant_id, endpoint_id, event_id, payload_hash, attempt_no, next_retry_at)
            SELECT ?::bigint, ?::bigint, ?::uuid, ?, 1 + coalesce(max(attempt_no), 0), now() + make_interval(secs => ?) FROM webhook_deliveries WHERE endpoint_id = ? AND event_id = ?::uuid
            ON CONFLICT DO NOTHING RETURNING id', [Ctx::tenant(), $endpointId, $eventId, hash('sha256', $body), $delay, $endpointId, $eventId])?->id;
        if ($id !== null && $delay === 0) {
            Deliver::dispatch(Ctx::tenant(), (int) $id)->onQueue('fanout');
        }
    }

    public function deliver(int $deliveryId): void
    {
        $d = DB::selectOne("UPDATE webhook_deliveries SET next_retry_at = now() + interval '2 minutes' WHERE id = ? AND tenant_id = ? AND final_state = 'PENDING' AND next_retry_at <= now() RETURNING *", [$deliveryId, Ctx::tenant()]);
        if ($d === null) {
            return;
        }
        $e = T::find('webhook_endpoints', (int) $d->endpoint_id);
        if (! $e->active) {
            T::q('webhook_deliveries')->where('id', $d->id)->update(['final_state' => 'EXHAUSTED', 'next_retry_at' => null]);

            return;
        }
        $body = (string) T::q('webhook_events')->where('event_id', $d->event_id)->value('body');
        $ts = (string) time();
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'LalaPay-Webhooks/1', 'X-Timestamp' => $ts, 'X-Signature' => hash_hmac('sha256', $ts.'.'.$body, $this->secrets->get($e->secret_ref)), 'X-LalaPay-Event-Id' => $d->event_id];
        if ($e->previous_secret_ref !== null && strtotime((string) $e->previous_secret_until) > time()) {
            $headers['X-Signature-Previous'] = hash_hmac('sha256', $ts.'.'.$body, $this->secrets->get($e->previous_secret_ref));
        }
        $start = hrtime(true);
        [$code, $error] = SafeHttp::post($e->url, $headers, $body);
        $ms = (int) ((hrtime(true) - $start) / 1e6);
        $ok = $code >= 200 && $code < 300;
        Tx::run(function () use ($d, $e, $code, $error, $ms, $ok, $ts): void {
            $row = ['response_code' => $code ?: null, 'response_ms' => $ms, 'signature_meta' => json_encode(['timestamp' => $ts, 'error' => $error]), 'next_retry_at' => null];
            if ($ok) {
                T::q('webhook_deliveries')->where('id', $d->id)->update($row + ['final_state' => 'DELIVERED']);
                T::q('webhook_endpoints')->where('id', $e->id)->where('consecutive_failures', '>', 0)->update(['consecutive_failures' => 0]);

                return;
            }
            $wait = self::RETRY_AFTER[(int) $d->attempt_no - 1] ?? null;
            T::q('webhook_deliveries')->where('id', $d->id)->update($row + ['final_state' => 'EXHAUSTED']);
            if ($wait !== null) {
                T::put('webhook_deliveries', ['endpoint_id' => $e->id, 'event_id' => $d->event_id, 'payload_hash' => $d->payload_hash, 'attempt_no' => $d->attempt_no + 1, 'next_retry_at' => DB::raw('now() + make_interval(secs => '.($wait + random_int(0, (int) ($wait / 5))).')')]);
            }
            T::q('webhook_endpoints')->where('id', $e->id)->increment('consecutive_failures');
            $now = T::lock('webhook_endpoints', (int) $e->id);
            if ($now->active && $now->consecutive_failures >= 30) {
                T::q('webhook_endpoints')->where('id', $e->id)->update(['active' => false, 'disabled_reason' => 'No good answer 30 times in a row.', 'updated_at' => DB::raw('now()')]);
                Trail::audit('webhook.endpoint_disabled', 'webhook_endpoints', (int) $e->id, null, ['failures' => (int) $now->consecutive_failures]);
                Outbox::emit('webhook.endpoint_disabled', 'WEBHOOK_ENDPOINT', (int) $e->id, ['url' => $e->url]);
            }
        });
    }

    /** Send again whatever is due. Runs every minute. */
    public function due(): int
    {
        $rows = DB::select("SELECT id, tenant_id FROM webhook_deliveries WHERE final_state = 'PENDING' AND next_retry_at <= now() ORDER BY next_retry_at LIMIT 500");
        foreach ($rows as $r) {
            Deliver::dispatch((int) $r->tenant_id, (int) $r->id)->onQueue('fanout');
        }

        return count($rows);
    }

    /** The same message again with the same event_id. */
    public function redeliver(string $eventId, ?int $endpointId = null): int
    {
        $e = T::q('webhook_events')->where('event_id', $eventId)->first() ?? throw DomainError::notFound();
        $ends = T::q('webhook_endpoints')->where(['integration_id' => $e->integration_id, 'active' => true])->when($endpointId !== null, static fn ($q) => $q->where('id', $endpointId))->pluck('id');
        foreach ($ends as $id) {
            $this->plan((int) $id, $eventId, $e->body);
        }
        Trail::audit('webhook.redelivered', 'webhook_events', null, null, ['event_id' => $eventId, 'endpoints' => $ends->all()]);

        return $ends->count();
    }

    /**
     * @param  list<string>  $types
     * @return array{endpoint: object, secret: string} the secret is shown once
     */
    public function register(int $integrationId, string $url, array $types): array
    {
        T::find('tenant_provider_integrations', $integrationId);
        if (! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false || strlen($url) > 500) {
            throw DomainError::validation(['url' => 'HTTPS']);
        }
        if (array_diff($types, array_values(self::MAP)) !== []) {
            throw DomainError::validation(['event_types' => 'UNKNOWN']);
        }
        $secret = 'whs_'.bin2hex(random_bytes(24));

        return Tx::run(function () use ($integrationId, $url, $types, $secret): array {
            $id = T::insert('webhook_endpoints', ['integration_id' => $integrationId, 'url' => $url, 'secret_ref' => $this->secrets->put('webhook', $secret), 'event_types' => $types]);
            Trail::audit('webhook.endpoint_added', 'webhook_endpoints', $id, null, ['url' => $url, 'events' => $types]);

            return ['endpoint' => T::find('webhook_endpoints', $id), 'secret' => $secret];
        });
    }

    /** Both secrets sign for 15 minutes, so the other side can switch without losing a message. */
    public function rotateSecret(int $endpointId): string
    {
        $secret = 'whs_'.bin2hex(random_bytes(24));
        Tx::run(function () use ($endpointId, $secret): void {
            $e = T::lock('webhook_endpoints', $endpointId);
            T::q('webhook_endpoints')->where('id', $e->id)->update(['previous_secret_ref' => $e->secret_ref, 'previous_secret_until' => DB::raw("now() + interval '15 minutes'"), 'secret_ref' => $this->secrets->put('webhook', $secret), 'updated_at' => DB::raw('now()')]);
            Trail::audit('webhook.secret_rotated', 'webhook_endpoints', (int) $e->id);
        });

        return $secret;
    }

    public function setActive(int $endpointId, bool $active): void
    {
        Tx::run(static function () use ($endpointId, $active): void {
            $e = T::lock('webhook_endpoints', $endpointId);
            T::q('webhook_endpoints')->where('id', $e->id)->update(['active' => $active, 'consecutive_failures' => 0, 'disabled_reason' => $active ? null : 'Switched off by '.strtolower(Ctx::actor()->realm).'.', 'updated_at' => DB::raw('now()')]);
            Trail::audit($active ? 'webhook.endpoint_enabled' : 'webhook.endpoint_disabled', 'webhook_endpoints', (int) $e->id);
        });
    }

    /** @return list<array<string, mixed>> */
    public static function endpoints(?int $integrationId = null): array
    {
        return T::q('webhook_endpoints')->when($integrationId !== null, static fn ($q) => $q->where('integration_id', $integrationId))->orderByDesc('id')->get()
            ->map(static fn (object $e): array => ['id' => (int) $e->id, 'url' => $e->url, 'event_types' => T::json($e->event_types), 'active' => $e->active, 'failures' => (int) $e->consecutive_failures, 'disabled_reason' => $e->disabled_reason, 'created_at' => Ref::iso($e->created_at)])->all();
    }

    public static function log(?int $integrationId = null): Builder
    {
        return DB::table('webhook_deliveries as d')->where('d.tenant_id', Ctx::tenant())->join('webhook_events as v', 'v.event_id', '=', 'd.event_id')->join('webhook_endpoints as e', 'e.id', '=', 'd.endpoint_id')
            ->when($integrationId !== null, static fn ($q) => $q->where('v.integration_id', $integrationId))->select('d.*', 'v.event_type', 'v.resource_ref', 'v.body', 'e.url');
    }

    /** @return array<string, mixed> */
    public static function logWire(object $d): array
    {
        return ['id' => (int) $d->id, 'event_id' => $d->event_id, 'event_type' => $d->event_type, 'resource_ref' => $d->resource_ref, 'url' => $d->url, 'attempt' => (int) $d->attempt_no, 'http_status' => $d->response_code, 'took_ms' => $d->response_ms,
            'result' => $d->final_state === 'EXHAUSTED' ? 'FAILED' : $d->final_state, 'error' => T::json($d->signature_meta)['error'] ?? null, 'next_try_at' => Ref::iso($d->next_retry_at), 'at' => Ref::iso($d->created_at), 'body' => json_decode($d->body, true)];
    }
}

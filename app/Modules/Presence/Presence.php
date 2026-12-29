<?php

declare(strict_types=1);

namespace App\Modules\Presence;

use App\Kernel\Tenancy\Ctx;
use App\Modules\Demo\OpenDemo;
use App\Modules\Tenancy\Settings;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Who is really there right now. Kept in Redis only; if Redis is gone everybody counts as offline and nothing new is routed. */
final class Presence
{
    public const STATES = ['ACTIVE', 'IDLE', 'AWAY', 'BUSY', 'OFFLINE', 'LIFECYCLE_RESTRICTED'];

    public function beat(int $agentId, string $device, bool $interacted, bool $visible): string
    {
        $now = time();
        $p = $this->read($agentId);
        $d = $p['devices'][$device] ?? ['interaction' => $now, 'beats' => 0];
        $p['devices'][$device] = ['beat' => $now, 'visible' => $visible, 'interaction' => $interacted ? $now : $d['interaction'], 'beats' => $d['beats'] + 1];
        $p['devices'] = array_filter($p['devices'], static fn (array $x): bool => $x['beat'] > $now - 3600);
        $before = $p['seen'] ?? null;
        $p['seen'] = $now;
        $this->write($agentId, $p);
        $state = $this->state($agentId);
        $this->accumulate($agentId, $state, $before === null ? 0 : min($now - $before, 90), $before !== null && $now - $before > 90);

        return $state;
    }

    public function busy(int $agentId, bool $busy): void
    {
        $p = $this->read($agentId);
        $p['busy'] = $busy;
        $this->write($agentId, $p);
    }

    public function forget(int $agentId): void
    {
        $this->store()->forget($this->key($agentId));
    }

    public function state(int $agentId, ?object $settings = null): string
    {
        return $this->states([$agentId], $settings)[$agentId];
    }

    /**
     * Many agents with one question.
     *
     * @param  list<int>  $agentIds
     * @return array<int, string>
     */
    public function states(array $agentIds, ?object $settings = null): array
    {
        if ($agentIds === []) {
            return [];
        }
        try {
            $kept = $this->store()->many(array_map($this->key(...), $agentIds));
        } catch (\Throwable $e) {
            report($e);

            return array_fill_keys($agentIds, 'OFFLINE');
        }
        $s = $settings ?? Settings::row();
        $out = [];
        foreach ($agentIds as $id) {
            $out[$id] = $this->stateOf($kept[$this->key($id)] ?? ['devices' => []], $s);
        }

        return $out;
    }

    /** @param array{devices: array<string, array{beat: int, visible: bool, interaction: int, beats: int}>, busy?: bool, seen?: int} $p */
    private function stateOf(array $p, object $s): string
    {
        $now = time();
        if ($p['devices'] !== [] && ! ($p['busy'] ?? false) && OpenDemo::on() && $now - max(array_column($p['devices'], 'beat')) < OpenDemo::AT_WORK_SECONDS) {
            return 'ACTIVE';
        }
        $live = array_filter($p['devices'], static fn (array $d): bool => $d['beat'] >= $now - $s->presence_heartbeat_loss_seconds);
        if ($live === []) {
            return 'OFFLINE';
        }
        $quiet = $now - max(array_column($live, 'interaction'));

        return match (true) {
            $quiet >= $s->presence_offline_seconds => 'OFFLINE',
            (bool) ($p['busy'] ?? false) => 'BUSY',
            $quiet < $s->presence_idle_seconds => 'ACTIVE',
            $quiet < $s->presence_away_seconds => 'IDLE',
            default => 'AWAY',
        };
    }

    /** May this agent receive something new? ACTIVE always, IDLE only if the company switched that on, anything else never. */
    public function routable(int $agentId, ?object $settings = null): bool
    {
        return $this->whoIsRoutable([$agentId], $settings) !== [];
    }

    /**
     * @param  list<int>  $agentIds
     * @return list<int> those who may receive something new
     */
    public function whoIsRoutable(array $agentIds, ?object $settings = null): array
    {
        $s = $settings ?? Settings::row();
        $states = $this->states($agentIds, $s);

        return array_values(array_filter($agentIds, static fn (int $id): bool => $states[$id] === 'ACTIVE' || ($states[$id] === 'IDLE' && $s->route_to_idle_agents)));
    }

    public function lastSeen(int $agentId): ?int
    {
        return $this->read($agentId)['seen'] ?? null;
    }

    private function accumulate(int $agentId, string $state, int $seconds, bool $gap): void
    {
        $tz = Settings::tenant()->timezone;
        $col = match ($state) {
            'ACTIVE', 'BUSY' => 'active_screen_seconds', 'IDLE' => 'idle_seconds', default => 'away_seconds'
        };
        $processing = DB::table('withdrawal_assignments as a')->join('withdrawal_requests as w', 'w.id', '=', 'a.withdrawal_id')
            ->where('a.tenant_id', Ctx::tenant())->where('a.agent_id', $agentId)->whereNull('a.revoked_at')->where('w.status', 'PROCESSING')->exists() ? $seconds : 0;
        DB::insert("INSERT INTO agent_presence_aggregates (tenant_id, agent_id, period_start, logged_in_seconds, connected_seconds, $col, processing_seconds, heartbeat_gaps)
            VALUES (?, ?, (date_trunc('day', now() AT TIME ZONE ?)) AT TIME ZONE ?, ?, ?, ?, ?, ?)
            ON CONFLICT (agent_id, period_kind, period_start) DO UPDATE SET logged_in_seconds = agent_presence_aggregates.logged_in_seconds + excluded.logged_in_seconds,
              connected_seconds = agent_presence_aggregates.connected_seconds + excluded.connected_seconds, $col = agent_presence_aggregates.$col + excluded.$col,
              processing_seconds = agent_presence_aggregates.processing_seconds + excluded.processing_seconds,
              heartbeat_gaps = agent_presence_aggregates.heartbeat_gaps + excluded.heartbeat_gaps, updated_at = now(),
              availability_pct = round(100.0 * (agent_presence_aggregates.active_screen_seconds + CASE WHEN ? = 'active_screen_seconds' THEN excluded.connected_seconds ELSE 0 END)
                / greatest(1, agent_presence_aggregates.connected_seconds + excluded.connected_seconds), 2)",
            [Ctx::tenant(), $agentId, $tz, $tz, $seconds, $seconds, $seconds, $processing, $gap ? 1 : 0, $col]);
    }

    /** @return array{devices: array<string, array{beat: int, visible: bool, interaction: int, beats: int}>, busy?: bool, seen?: int} */
    private function read(int $agentId): array
    {
        return $this->store()->get($this->key($agentId)) ?? ['devices' => []];
    }

    /** @param array<string, mixed> $p */
    private function write(int $agentId, array $p): void
    {
        $this->store()->put($this->key($agentId), $p, 86400);
    }

    private function key(int $agentId): string
    {
        return 't:'.Ctx::tenant().':presence:'.$agentId;
    }

    private function store(): Repository
    {
        return Cache::store(config('lalapay.presence.store'));
    }
}

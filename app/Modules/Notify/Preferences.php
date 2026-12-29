<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Own choice, else the company's default, else on. */
final class Preferences
{
    public const CHANNELS = ['AGENT' => ['IN_APP', 'PUSH', 'TELEGRAM', 'SOUND'], 'TENANT' => ['IN_APP', 'SOUND']];

    public static function on(string $realm, int $id, string $type, string $channel): bool
    {
        $rows = T::q('notification_preferences')->where(['type' => $type, 'channel' => $channel])
            ->where(static fn ($q) => $q->where(['owner_realm' => $realm, 'owner_id' => $id])->orWhere('owner_realm', 'TENANT_DEFAULT'))->get()->keyBy('owner_realm');

        return (bool) ($rows[$realm]->enabled ?? $rows['TENANT_DEFAULT']->enabled ?? ($channel !== 'SOUND' || (Messages::AGENT[$type][2] ?? false)));
    }

    /** @return list<array<string, mixed>> */
    public static function list(string $realm, int $id): array
    {
        $out = [];
        foreach ($realm === 'AGENT' ? Messages::AGENT : Messages::STAFF as $type => $m) {
            $channels = [];
            foreach (self::CHANNELS[$realm] as $c) {
                $locked = $realm === 'AGENT' && $c === 'IN_APP' && $m[1];
                $channels[$c] = ['on' => $locked || self::on($realm, $id, $type, $c), 'locked' => $locked];
            }
            $out[] = ['type' => $type, 'label' => $m[0], 'channels' => $channels];
        }

        return $out;
    }

    public static function set(string $realm, int $id, string $type, string $channel, bool $on): void
    {
        $known = $realm === 'AGENT' || $realm === 'TENANT_DEFAULT' ? Messages::AGENT : Messages::STAFF;
        if (! isset($known[$type]) || ! in_array($channel, self::CHANNELS[$realm] ?? self::CHANNELS['AGENT'], true)) {
            throw DomainError::validation(['type' => 'UNKNOWN']);
        }
        if ($realm === 'AGENT' && $channel === 'IN_APP' && $known[$type][1] && ! $on) {
            throw DomainError::validation(['channel' => 'LOCKED']);
        }
        DB::insert('INSERT INTO notification_preferences (tenant_id, owner_realm, owner_id, type, channel, enabled) VALUES (?,?,?,?,?,?)
            ON CONFLICT (tenant_id, owner_realm, owner_id, type, channel) DO UPDATE SET enabled = excluded.enabled, updated_at = now()', [Ctx::tenant(), $realm, $id, $type, $channel, $on ? 't' : 'f']);
    }
}

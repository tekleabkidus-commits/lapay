<?php

declare(strict_types=1);

namespace App\Modules\Realtime;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Notify\Subject;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;

/** Tells open screens "something changed, read it again". No amounts and no personal data travel this way. */
final class Realtime implements EventHandler
{
    /** After a failure, nobody knocks for half a minute. */
    private const DOWN = 'realtime:down';

    public function handle(Event $event): void
    {
        if (Ctx::tenantOrNull() === null) {
            self::send(['private-platform'], ['id' => $event->id, 'type' => $event->type]);

            return;
        }
        $channels = ['private-tenant.'.Ctx::tenant(), ...array_map(static fn (int $id): string => 'private-agent.'.$id, Subject::agentIds($event))];
        self::send($channels, ['id' => $event->id, 'type' => $event->type, 'ref' => $event->payload['reference'] ?? null, 'version' => $event->version]);
    }

    /**
     * @param  list<string>  $channels
     * @param  array<string, mixed>  $data
     */
    public static function send(array $channels, array $data): void
    {
        if (Cache::has(self::DOWN)) {
            return;
        }
        try {
            Broadcast::connection()->broadcast($channels, 'changed', $data);
        } catch (\Throwable $e) {
            // Screens also ask by themselves every few seconds.
            Cache::put(self::DOWN, 1, 30);
            report($e);
        }
    }

    /** @return array{key: string, host: string, port: int, tls: bool}|null */
    public static function clientConfig(): ?array
    {
        $c = config('broadcasting.connections.reverb');
        if (config('broadcasting.default') !== 'reverb' || ! is_string($c['key'] ?? null) || $c['key'] === '') {
            return null;
        }

        return ['key' => $c['key'], 'host' => (string) (config('lalapay.realtime_host') ?: $c['options']['host']), 'port' => (int) $c['options']['port'], 'tls' => ($c['options']['scheme'] ?? 'https') === 'https'];
    }

    /** Which channel may this person listen to? */
    public static function mayListen(string $channel): bool
    {
        return $channel === self::channelOf(Ctx::actor());
    }

    public static function channelOf(Actor $a): ?string
    {
        return match ($a->realm) {
            'AGENT' => 'private-agent.'.$a->id, 'TENANT' => 'private-tenant.'.Ctx::tenant(), 'SAAS' => 'private-platform', default => null,
        };
    }
}

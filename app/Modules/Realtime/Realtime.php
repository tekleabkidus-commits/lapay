<?php

declare(strict_types=1);

namespace App\Modules\Realtime;

use App\Kernel\Events\Event;
use App\Kernel\Events\HandlesMany;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Notify\Subject;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;

/** Tells open screens "something changed, read it again". No amounts and no personal data travel this way. */
final class Realtime implements HandlesMany
{
    private const OFFICE_SECONDS = 3;

    /** After a failure, nobody knocks for half a minute. */
    private const DOWN = 'realtime:down';

    public function handle(Event $event): void
    {
        $this->handleMany([$event]);
    }

    /** One message for each screen is enough, however much happened: it only says "read it again". */
    public function handleMany(array $events): void
    {
        $event = $events[array_key_last($events)];
        $data = count($events) > 1 ? ['type' => 'several'] : ['id' => $event->id, 'type' => $event->type, 'ref' => $event->payload['reference'] ?? null, 'version' => $event->version];
        if (Ctx::tenantOrNull() === null) {
            self::send(['private-platform'], count($events) > 1 ? $data : ['id' => $event->id, 'type' => $event->type]);

            return;
        }
        $agents = [];
        foreach ($events as $e) {
            $about = $e->resourceType !== 'WITHDRAWAL' && isset($e->payload['agent_id']) ? 'agent:'.$e->payload['agent_id'] : $e->resourceType.':'.$e->resourceId;
            $agents[$about] ??= Subject::agentIds($e);
        }
        $channels = array_map(static fn (int $id): string => 'private-agent.'.$id, array_values(array_unique(array_merge(...array_values($agents)))));
        if ($channels !== []) {
            self::send($channels, $data);
        }
        self::office(Ctx::tenant(), $data);
    }

    /**
     * An office hears of everybody's work. In a busy hour that would be many messages a second to every open screen, and each says only
     * "read it again". So the first change goes out at once, and one more message follows for all changes of the next seconds.
     *
     * @param  array<string, mixed>  $data
     */
    private static function office(int $tenant, array $data): void
    {
        $key = 'realtime:office:'.$tenant;
        if (Cache::add($key, 1, self::OFFICE_SECONDS)) {
            self::send(['private-tenant.'.$tenant], $data);
        } elseif (Cache::add($key.':later', 1, self::OFFICE_SECONDS)) {
            // One second later than the mark ends, so no change can fall between the two.
            TellOffice::dispatch($tenant)->onQueue('fanout')->delay(self::OFFICE_SECONDS + 1);
        }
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

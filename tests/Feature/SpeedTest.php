<?php

declare(strict_types=1);

use App\Http\Checkout\QuickStatus;
use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Events\EventMap;
use App\Kernel\Events\HandleEvent;
use App\Kernel\Events\HandleEvents;
use App\Kernel\Events\HandlesMany;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\RelayOutbox;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\StatusMemory;
use App\Modules\Deposits\Deposits;
use App\Modules\Limits\Limits;
use App\Modules\Notify\Messages;
use App\Modules\Notify\Notifier;
use App\Modules\Presence\Presence;
use App\Modules\Realtime\Realtime;
use App\Modules\Realtime\TellOffice;
use App\Modules\Routing\Routing;
use App\Modules\Tenancy\Methods;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Http;
use Tests\World;

/** @return array{list<string>, mixed} the questions to the database, and the answer */
function asked(callable $do): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $r = $do();
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return [$log, $r];
}

it('answers a waiting player who asks again without the database, and never with an old answer', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $t = playerToken($w);
    $poll = static fn () => Http::player($w, $t, 'GET', '/transaction')->assertOk();
    expect($poll()->json('data'))->toBeNull();
    $d = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertStatus(201)->json('data');
    $first = $poll()->assertJsonPath('data.status', 'AWAITING_PAYMENT');
    [$log, $second] = asked($poll);
    expect($log)->toBe([])->and($second->json('data.pay_to'))->toBe($d['pay_to']);
    $same = static fn ($r): array => array_diff_key($r->json('data'), ['server_time' => 1, 'poll_after' => 1]);
    expect($same($second))->toBe($same($first))->and($second->headers->get('X-Poll-After'))->toBe((string) $second->json('data.poll_after'));

    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'CBE998877'])->assertOk();
    $poll()->assertJsonPath('data.status', 'PAYMENT_SUBMITTED')->assertJsonMissingPath('data.pay_to');
    $poll()->assertJsonPath('data.status', 'PAYMENT_SUBMITTED');
    Http::agent($w, $agent, 'POST', '/deposits/'.$d['reference'].'/confirm', ['verified' => true])->assertOk();
    $poll()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.final', true);
    $w->assertSound();
});

it('forgets an answer that was read just before a change', function (): void {
    $w = World::make();
    $w->agent();
    $d = $w->deposit();
    $s = T::find('checkout_sessions', (int) $d->checkout_session_id);
    $token = 'cs_'.str_repeat('a', 64);
    $pace = ['kind' => 'DEPOSIT', 'state' => 'AWAITING_PAYMENT', 'changed' => time(), 'ends' => null];
    $mark = StatusMemory::mark((int) $s->id);
    // Between reading and keeping, the player pays in another window.
    app(Deposits::class)->submitPayment($s, 'CBE112233', null);
    StatusMemory::keep($s, $token, $mark, ['status' => 'AWAITING_PAYMENT', 'final' => false], $pace);
    expect(StatusMemory::recall($token))->toBeNull();
    // A change that is undone was no change.
    $mark = StatusMemory::mark((int) $s->id);
    try {
        DB::transaction(static function () use ($d): void {
            app(Deposits::class)->paymentNotFound($d->reference, null, null, true);
            throw new RuntimeException('undone');
        });
    } catch (RuntimeException) {
    }
    expect(StatusMemory::mark((int) $s->id))->toBe($mark)->and($w->status($d))->toBe('PAYMENT_SUBMITTED');
});

it('keeps no account number that somebody could read in the cache', function (): void {
    $w = World::make();
    $w->agent();
    $t = playerToken($w);
    $number = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.pay_to.number');
    Http::player($w, $t, 'GET', '/transaction')->assertJsonPath('data.pay_to.number', $number);
    $kept = (string) Cache::get(StatusMemory::answerKey($t));
    expect($kept)->not->toBe('')->not->toContain($number)->not->toContain($t);
});

it('does the quick answer only for exactly that question', function (): void {
    $ask = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/checkout/v1/transaction', 'HTTP_AUTHORIZATION' => 'Bearer cs_'.str_repeat('b', 64)];
    $file = tempnam(sys_get_temp_dir(), 'cfg');
    // A cache that is not Redis: the application answers.
    file_put_contents($file, "<?php return ['cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]], 'database' => []];");
    foreach ([$ask, ['REQUEST_METHOD' => 'POST'] + $ask, ['REQUEST_URI' => '/checkout/v1/session'] + $ask, ['HTTP_AUTHORIZATION' => 'Bearer x'] + $ask, []] as $server) {
        expect(QuickStatus::handle($server, $file))->toBeFalse();
    }
    expect(QuickStatus::handle($ask, '/nothing/here.php'))->toBeFalse();
    unlink($file);
});

it('asks less often while a person or the player has to act', function (): void {
    expect(StatusMemory::pace('DEPOSIT', 'AWAITING_PAYMENT', false, 5, 600))->toBe(30)
        ->and(StatusMemory::pace('DEPOSIT', 'AWAITING_PAYMENT', false, 5, 8))->toBe(10)
        ->and(StatusMemory::pace('DEPOSIT', 'AWAITING_PAYMENT', false, 5, -90))->toBe(3)
        ->and(StatusMemory::pace('DEPOSIT', 'PAYMENT_SUBMITTED', false, 5, null))->toBe(5)
        ->and(StatusMemory::pace('DEPOSIT', 'PROVIDER_CREDIT_PENDING', false, 5, null))->toBe(3)
        ->and(StatusMemory::pace('WITHDRAWAL', 'PROCESSING', false, 200, null))->toBe(8)
        ->and(StatusMemory::pace('WITHDRAWAL', 'PROCESSING', false, 5000, null))->toBe(30)
        ->and(StatusMemory::pace('DEPOSIT', 'CONFIRMED', true, 5, null))->toBe(60);
});

it('finds the limits of all banks with one question, and the same ones as before', function (): void {
    $w = World::make();
    $m = Methods::query()->get();
    $one = $m->firstWhere('code', 'TELEBIRR');
    $check = static function () use ($m): void {
        [$log, $all] = asked(static fn (): array => Limits::boundsOf('DEPOSIT', $m, 'ETB'));
        expect($log)->toHaveCount(1);
        foreach ($m as $x) {
            foreach (['min', 'max'] as $i => $side) {
                $strict = array_filter([Limits::value('deposit_'.$side, null, (int) $x->id), $x->{$side.'_amount'}, $x->{'catalog_'.$side}], static fn ($v): bool => $v !== null);
                $want = null;
                foreach ($strict as $v) {
                    $v = Money::db((string) $v, 'ETB');
                    $want = $want === null || ($side === 'min' ? $v->gt($want) : $v->lt($want)) ? $v : $want;
                }
                expect($all[(int) $x->id][$i]?->amount)->toBe($want?->amount);
            }
        }
    };
    $check();
    $by = $w->staff['OWN'];
    T::q('tenant_limits')->delete();
    T::put('tenant_limits', ['limit_key' => 'deposit_max', 'value' => '9000.00', 'updated_by' => $by]);
    T::put('tenant_limits', ['limit_key' => 'deposit_max', 'value' => '700.00', 'payment_method_id' => $one->id, 'updated_by' => $by]);
    T::put('tenant_limits', ['limit_key' => 'deposit_min', 'value' => '250.00', 'updated_by' => $by]);
    $check();
    expect(Limits::bounds('DEPOSIT', $one, 'ETB')[1]->amount)->toBe('700.00');
});

it('still stops one player who asks far too often', function (): void {
    $w = World::make();
    $w->agent();
    $t = playerToken($w);
    Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertStatus(201);
    for ($i = 0; $i < 89; $i++) {
        Http::player($w, $t, 'GET', '/transaction')->assertOk();
    }
    $r = Http::player($w, $t, 'GET', '/transaction')->assertStatus(429);
    expect((int) $r->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

it('tells the people about every event that has a message for them', function (): void {
    // Only these events reach the notifications, so a forgotten one would be silent.
    preg_match_all("/^            ((?:'[a-z_]+\\.[a-z_]+'(?:, )?)+) =>/m", (string) file_get_contents(app_path('Modules/Notify/Messages.php')), $arms);
    preg_match_all("/'([^']+)'/", implode(' ', $arms[1]), $names);
    expect(array_values(array_unique($names[1])))->toEqualCanonicalizing(Messages::EVENTS)->and(Messages::EVENTS)->toContain('deposit.payment_submitted', 'withdrawal.assigned');
    foreach (['deposit.assigned', 'deposit.confirmed', 'deposit.provider_credit_pending'] as $quiet) {
        expect(array_column(app(EventMap::class)->handlersFor($quiet), 0))->toContain(Realtime::class)->not->toContain(Notifier::class);
    }
});

it('chooses among many agents with a few questions, and never one who is away', function (): void {
    $w = World::make();
    $w->enter();
    $few = $w->agent();
    $method = (int) Methods::byCode('TELEBIRR')->id;
    [$one, $list] = asked(static fn (): array => app(Routing::class)->candidates('DEPOSIT', $method, 'DP-FIRST'));
    expect($list)->toBe([$few]);
    $agents = [$few];
    for ($i = 0; $i < 45; $i++) {
        $agents[] = $w->agent();
    }
    [$many, $list] = asked(static fn (): array => app(Routing::class)->candidates('DEPOSIT', $method, 'DP-SECOND'));
    expect(count($many))->toBe(count($one))->and($list)->not->toBeEmpty()->and(array_diff($list, $agents))->toBe([]);
    [$again, $same] = asked(static fn (): array => app(Routing::class)->candidates('DEPOSIT', $method, 'DP-SECOND'));
    expect($same)->toBe($list)->and(count($again))->toBeLessThan(count($many));

    // The shared numbers never bring back somebody who left a moment ago.
    app(Presence::class)->forget($list[0]);
    expect(app(Routing::class)->candidates('DEPOSIT', $method, 'DP-SECOND'))->not->toContain($list[0])->not->toBeEmpty();
});

it('tells an agent every change, and an office at once and then in one go', function (): void {
    $sent = [];
    Broadcast::shouldReceive('connection')->andReturnUsing(static function () use (&$sent): object {
        return new class($sent)
        {
            /** @param list<string> $sent */
            public function __construct(private array &$sent) {}

            /**
             * @param  list<string>  $channels
             * @param  array<string, mixed>  $data
             */
            public function broadcast(array $channels, string $event, array $data): void
            {
                array_push($this->sent, ...$channels);
            }
        };
    });
    $w = World::make();
    $agent = $w->agent();
    $w->enter();
    // Only what follows counts, not the news of making this company or of the tests before.
    Cache::flush();
    Queue::fake([TellOffice::class]);
    $sent = [];
    for ($i = 1; $i <= 5; $i++) {
        app(Realtime::class)->handle(new Event("e$i", 'agent.float_changed', 'AGENT', $agent, $i, [], (string) now()));
    }
    expect(array_count_values($sent))->toBe(["private-agent.$agent" => 5, 'private-tenant.'.$w->tenant => 1]);
    Queue::assertPushed(TellOffice::class, 1);
    (new TellOffice($w->tenant))->handle();
    expect(end($sent))->toBe('private-tenant.'.$w->tenant);
});

it('carries the events of a busy minute together', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $w->enter();
    Cache::flush();
    DB::table('outbox_messages')->update(['status' => 'PUBLISHED']);
    config(['queue.default' => 'redis']);
    Queue::fake();
    $write = static function (int $n) use ($agent): void {
        DB::transaction(static fn () => Outbox::emit('agent.float_changed', 'AGENT', $agent, ['agent_id' => $agent], $n));
        Outbox::nudge();
    };
    $write(1);
    $write(2);
    $write(3);
    Queue::assertPushed(RelayOutbox::class, 1); // It has not looked yet, so it will find all three.
    app(RelayOutbox::class)->handle(app(EventMap::class));
    Queue::assertPushed(HandleEvents::class, 1);
    Queue::assertPushed(HandleEvents::class, static fn (HandleEvents $j): bool => count($j->outboxIds) === 3 && $j->tenantId === $w->tenant);
    expect(DB::table('outbox_messages')->where('status', '<>', 'PUBLISHED')->count())->toBe(0);
    $write(4);
    Queue::assertPushed(RelayOutbox::class, 2); // The first one has looked already, so a new one is needed.
});

it('lets one broken handler repeat its own event only', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $w->enter();
    $seen = new ArrayObject;
    app()->bind('test.breaks', static fn (): EventHandler => new class($seen) implements EventHandler
    {
        /** @param ArrayObject<int, string> $seen */
        public function __construct(private ArrayObject $seen) {}

        public function handle(Event $event): void
        {
            if ($event->version === 2) {
                throw new RuntimeException('broken on purpose');
            }
            $this->seen->append('one '.$event->version);
        }
    });
    app()->bind('test.together', static fn (): EventHandler => new class($seen) implements HandlesMany
    {
        /** @param ArrayObject<int, string> $seen */
        public function __construct(private ArrayObject $seen) {}

        public function handle(Event $event): void {}

        public function handleMany(array $events): void
        {
            $this->seen->append('together '.count($events).' '.Ctx::tenant());
        }
    });
    $map = new EventMap;
    $map->on('agent.float_changed', 'test.breaks');
    $map->on('agent.float_changed', 'test.together');
    Queue::fake();
    DB::transaction(static function () use ($agent): void {
        foreach ([1, 2, 3] as $n) {
            Outbox::emit('agent.float_changed', 'AGENT', $agent, [], $n);
        }
    });
    $ids = DB::table('outbox_messages')->where('resource_id', $agent)->where('event_type', 'agent.float_changed')->orderByDesc('id')->limit(3)->pluck('id')->map(intval(...))->all();
    (new HandleEvents($ids, $w->tenant, 'fanout'))->handle($map);
    expect($seen->getArrayCopy())->toBe(['one 1', 'one 3', 'together 3 '.$w->tenant]);
    Queue::assertPushed(HandleEvent::class, 1);
    Queue::assertPushed(HandleEvent::class, static fn (HandleEvent $j): bool => $j->handler === 'test.breaks' && $j->outboxId === $ids[1]);
});

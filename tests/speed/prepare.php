<?php

declare(strict_types=1);

// Fills an empty database with companies, agents and payments for tests/speed/measure.mjs. Usage: php tests/speed/prepare.php out.json
// It writes test companies only, and refuses a system that is not on this machine.
use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Support\Ref;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Deposits\Deposits;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\Tenancy\Methods;
use Illuminate\Contracts\Console\Kernel;
use Tests\World;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost'], true)) {
    exit("Refusing: this fills the database with pretend payments and may only run against a database on this machine.\n");
}
// The history is made in one go; it does not wait for the queue worker.
config(['queue.default' => 'sync', 'broadcasting.default' => 'null']);

$out = ['players' => [], 'openPages' => [], 'agents' => [], 'staff' => [], 'shops' => []];
$page = static fn (World $w, string $player): array => app(CheckoutSessions::class)->create($w->credential, ['direction' => 'DEPOSIT', 'player_id' => $player, 'player_name' => 'Abebe Kebede',
    'amount_policy' => ['type' => 'FIXED', 'amount' => '500.00'], 'currency' => 'ETB', 'allowed_methods' => null, 'return_context' => null, 'payout_destination' => null, 'locale' => null]);
$cookie = static fn (Realm $r, int $user, World $w): string => $r->cookie().'='.app(Sessions::class)->open($r, $user, $w->tenant, true, 'speed')[0];

// Companies with waiting players.
for ($c = 0; $c < 6; $c++) {
    $w = World::make();
    $agents = [];
    for ($a = 0; $a < 12; $a++) {
        $agents[] = $w->agent('90000000.00');
    }
    for ($i = 0; $i < 200; $i++) {
        ['session' => $s, 'token' => $token] = $page($w, "P$c-$i");
        app(Deposits::class)->create($s, Money::parse('500.00', 'ETB'), Methods::byCode('TELEBIRR'));
        if ($i % 6 !== 0) {
            app(Deposits::class)->submitPayment($s, 'S'.Ref::make('X'), null);
        }
        $out['players'][] = $token;
        if ($i % 2 === 0) {
            $out['openPages'][] = $page($w, "Q$c-$i")['token'];
        }
    }
    foreach ($agents as $a) {
        $out['agents'][] = $cookie(Realm::Agent, $a, $w);
    }
    foreach (['OWN', 'FIN', 'ADM'] as $r) {
        $out['staff'][] = $cookie(Realm::Tenant, $w->staff[$r], $w);
    }
    $out['slug'] = $w->slug;
}
// Companies with one agent each, for payments from the first click to the end.
for ($c = 0; $c < 8; $c++) {
    $w = World::make();
    $a = $w->agent('90000000.00');
    $out['shops'][] = ['slug' => $w->slug, 'key' => $w->credential->public_key_id, 'secret' => app(SecretStore::class)->get($w->credential->key_ref), 'agent' => $cookie(Realm::Agent, $a, $w)];
}
file_put_contents($argv[1], json_encode($out));
echo count($out['players']).' waiting players, '.count($out['agents'])." agents.\n";

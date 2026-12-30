<?php

declare(strict_types=1);

// Runs the crowd of players.mjs from a server of its own, inside a COPY of Lala Pay made for a load test. See docs/LOAD-TEST.md.
//
//   php tests/load/crowd.php wait                      the only process of the server for the crowd; it waits for orders
//   php tests/load/crowd.php start TARGET=30000 ...    gives an order (the names are those of players.mjs, and AGENTS)
//   php tests/load/crowd.php look                      what the crowd says, and what the database says
//
// The keys of the pretend company stay on that server. They are never printed.
use App\Modules\Demo\DemoWorld;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! config('lalapay.load_test') || ! config('lalapay.demo')) {
    exit("Only on a copy made for a load test.\n");
}
const ORDER = 'loadtest:order';
const SAID = 'loadtest:said';

if (($argv[1] ?? '') === 'start') {
    $order = [];
    foreach (array_slice($argv, 2) as $pair) {
        if (preg_match('/^(TARGET|RAMP|HOLD|SPIKE|SPIKE_SECONDS|FINISH|EACH|HURRY|AGENTS)=([0-9.]+)$/', $pair, $m) !== 1) {
            exit("Unknown: $pair\n");
        }
        $order[$m[1]] = $m[2];
    }
    Cache::put(ORDER, $order, 600);
    exit("Ordered.\n");
}

if (($argv[1] ?? '') === 'look') {
    echo implode("\n", array_slice(explode("\n", (string) Cache::get(SAID)), -(int) ($argv[2] ?? 60))), "\n";
    foreach ([
        'deposits' => 'SELECT status, count(*) AS n FROM deposit_requests GROUP BY 1',
        'paid twice or not at all' => "SELECT count(*) AS n FROM (SELECT d.status, count(l.id) AS times FROM deposit_requests d LEFT JOIN agent_float_ledger_entries l ON l.tenant_id = d.tenant_id AND l.transaction_reference = d.reference GROUP BY d.id) x WHERE (x.status = 'CONFIRMED') <> (x.times = 1)",
        'events left' => "SELECT count(*) AS n FROM outbox_messages WHERE status <> 'PUBLISHED'",
        'database' => "SELECT pg_size_pretty(pg_database_size(current_database())) AS size, (SELECT count(*) FROM pg_stat_activity) AS connections, current_setting('max_connections') AS allowed",
    ] as $what => $sql) {
        echo $what, ': ', json_encode(DB::connection('pgsql_owner')->select($sql)), "\n";
    }
    foreach (['financial', 'fanout', 'notifications', 'background'] as $queue) {
        echo "jobs waiting, $queue: ", Queue::size($queue), "\n";
    }
    exit;
}

$world = sys_get_temp_dir().'/world.json';
$node = is_executable(base_path('storage/node')) ? base_path('storage/node') : 'node';
while (true) {
    $order = Cache::pull(ORDER);
    if (! is_array($order)) {
        sleep(3);

        continue;
    }
    $said = '';
    $say = static function (string $line) use (&$said): void {
        $said = substr($said.$line, -200_000);
        Cache::put(SAID, $said, 86400);
        echo $line;
    };
    $say('Order: '.json_encode($order)."\n");
    try {
        file_put_contents($world, (string) json_encode(app(DemoWorld::class)->loadTest((int) ($order['AGENTS'] ?? 250))));
        chmod($world, 0600);
        $base = (string) config('app.url');
        $env = array_map(strval(...), $order) + ['BASE' => $base, 'LOAD_TEST_HOST' => (string) parse_url($base, PHP_URL_HOST), 'PATH' => (string) getenv('PATH')];
        $p = proc_open([$node, base_path('tests/load/players.mjs'), $world], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, sys_get_temp_dir(), $env);
        while (($line = fgets($pipes[1])) !== false) {
            $say($line);
        }
        $say('The crowd ended with '.proc_close($p)."\n");
    } catch (Throwable $e) {
        $say('Failed: '.$e::class.' '.substr($e->getMessage(), 0, 400)."\n");
    } finally {
        @unlink($world);
    }
}

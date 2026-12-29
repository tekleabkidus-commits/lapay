<?php

declare(strict_types=1);

use Illuminate\Support\Str;

$pool = static fn (string $queue, int $min, int $max): array => [
    'connection' => 'redis', 'queue' => [$queue], 'balance' => 'auto', 'autoScalingStrategy' => 'time', 'minProcesses' => $min, 'maxProcesses' => $max,
    'balanceMaxShift' => 2, 'balanceCooldown' => 3, 'maxTime' => 3600, 'maxJobs' => 1000, 'memory' => 160, 'tries' => 1, 'timeout' => 60, 'nice' => 0,
];
// Money has its own workers, so a wave of notifications or a slow webhook can never make a player wait.
$pools = ['financial' => $pool('financial', 2, 10), 'fanout' => $pool('fanout', 1, 6), 'background' => $pool('background', 1, 3), 'notifications' => $pool('notifications', 1, 4)];

return [
    'name' => env('HORIZON_NAME'),
    'domain' => null,
    'path' => 'horizon',
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'), '_').'_horizon:'),
    'middleware' => ['api-surface'],
    'waits' => ['redis:financial' => 30, 'redis:fanout' => 120, 'redis:notifications' => 300, 'redis:background' => 600],
    // Finished jobs are kept only for a short time: they live in the same memory as the waiting ones.
    'trim' => ['recent' => 10, 'pending' => 60, 'completed' => 10, 'recent_failed' => 10080, 'failed' => 10080, 'monitored' => 10080],
    'silenced' => [],
    'silenced_tags' => [],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'fast_termination' => false,
    'memory_limit' => 96,
    'defaults' => $pools,
    'environments' => ['production' => $pools, 'staging' => $pools, 'local' => $pools, '*' => $pools],
    'watch' => ['app', 'config', 'routes', 'composer.lock', '.env'],
];

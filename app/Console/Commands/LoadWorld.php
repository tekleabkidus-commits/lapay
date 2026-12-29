<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Demo\DemoWorld;
use Illuminate\Console\Command;

final class LoadWorld extends Command
{
    protected $signature = 'lalapay:load-world {--agents=60 : How many agents are at work}';

    protected $description = 'Makes the pretend company for a load test and prints what tests/load/players.mjs needs. Only on a copy made for that. Its output opens this copy, so throw it away with the copy.';

    public function handle(DemoWorld $world): int
    {
        try {
            $this->line((string) json_encode($world->loadTest(max(1, min(2000, (int) $this->option('agents')))), JSON_UNESCAPED_SLASHES));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

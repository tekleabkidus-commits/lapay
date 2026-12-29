<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Ops\LogPartitions;
use App\Modules\Tenancy\Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class Install extends Command
{
    protected $signature = 'lalapay:install';

    protected $description = 'Adds missing platform data (methods, permissions, features). Safe to run at every deployment.';

    public function handle(): int
    {
        // The catalogue belongs to the platform; the everyday login may only read most of it.
        DB::usingConnection('pgsql_owner', static fn () => Catalog::install());
        LogPartitions::prepare();
        $this->info('Platform data is complete.');

        return self::SUCCESS;
    }
}

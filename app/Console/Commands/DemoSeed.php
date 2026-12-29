<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Http\Site\DemoSite;
use App\Modules\Demo\DemoWorld;
use Illuminate\Console\Command;

final class DemoSeed extends Command
{
    protected $signature = 'lalapay:demo';

    protected $description = 'Adds demo betting companies, people, agents and payments. Only when LALAPAY_DEMO=true. Safe to run again.';

    public function handle(DemoWorld $world): int
    {
        if (! DemoSite::on()) {
            $this->line('Demo is off (LALAPAY_DEMO=true and LALAPAY_DEMO_KEY with at least 12 characters switch it on). Nothing was added.');

            return self::SUCCESS;
        }
        try {
            $world->build(fn (string $s) => $this->line($s));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('All sign-ins are on '.rtrim((string) config('lalapay.urls.app'), '/').'/demo (open it with LALAPAY_DEMO_KEY).');

        return self::SUCCESS;
    }
}

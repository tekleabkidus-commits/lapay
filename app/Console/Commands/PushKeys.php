<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

final class PushKeys extends Command
{
    protected $signature = 'lalapay:push-keys';

    protected $description = 'Makes the two keys for notifications on agents\' phones. Copy them into the settings once and never change them.';

    public function handle(): int
    {
        $k = VAPID::createVapidKeys();
        $this->line('VAPID_PUBLIC_KEY='.$k['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$k['privateKey'].'   (secret)');

        return self::SUCCESS;
    }
}

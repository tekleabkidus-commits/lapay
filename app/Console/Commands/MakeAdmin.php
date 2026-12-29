<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Kernel\Errors\DomainError;
use App\Modules\Identity\Realm;
use App\Modules\Organisation\People;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MakeAdmin extends Command
{
    protected $signature = 'lalapay:make-admin {--name=} {--email=} {--role=Platform Owner}';

    protected $description = 'Invites a Lala Pay person. They get an email with a link to choose a password.';

    public function handle(People $people): int
    {
        $email = (string) $this->option('email');
        $role = DB::table('roles')->whereNull('tenant_id')->where('name', (string) $this->option('role'))->value('id');
        if (trim((string) $this->option('name')) === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $role === null || ! str_starts_with((string) $this->option('role'), 'Platform')) {
            $this->error('Use: php artisan lalapay:make-admin --name="Your Name" --email=you@company.com');

            return self::FAILURE;
        }
        try {
            $people->invite(Realm::Saas, (string) $this->option('name'), $email, [(int) $role]);
        } catch (DomainError $e) {
            $this->error('Not possible: '.json_encode($e->envelope('')['fields'] ?? $e->getMessage()));

            return self::FAILURE;
        }
        $this->info('Invited. The email has a link to choose a password. The first sign-in asks for a code from an authenticator app.');

        return self::SUCCESS;
    }
}

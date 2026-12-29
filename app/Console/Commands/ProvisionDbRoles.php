<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ProvisionDbRoles extends Command
{
    protected $signature = 'lalapay:provision-db-roles';

    protected $description = 'Creates the everyday database login (DB_APP_USERNAME), which cannot change tables or rewrite the ledger.';

    public function handle(): int
    {
        $user = (string) config('lalapay.db_app.username');
        $password = (string) config('lalapay.db_app.password');
        if (preg_match('/^[a-z_][a-z0-9_]{2,62}$/', $user) !== 1 || strlen($password) < 16) {
            $this->warn('Skipped: set DB_APP_USERNAME (small letters) and DB_APP_PASSWORD (16 characters or more) first.');

            return self::SUCCESS;
        }
        $db = DB::connection('pgsql_owner');
        foreach (['app_rw', 'app_ro', 'app_certify'] as $role) {
            if ($db->selectOne('SELECT 1 AS x FROM pg_roles WHERE rolname = ?', [$role]) === null) {
                $db->statement("CREATE ROLE $role NOLOGIN");
            }
        }
        $quoted = $db->getPdo()->quote($password);
        $exists = $db->selectOne('SELECT 1 AS x FROM pg_roles WHERE rolname = ?', [$user]) !== null;
        $db->unprepared(($exists ? 'ALTER' : 'CREATE')." ROLE \"$user\" LOGIN PASSWORD $quoted");
        $db->unprepared("GRANT app_rw TO \"$user\"");
        $this->info('The everyday database login is ready.');

        return self::SUCCESS;
    }
}

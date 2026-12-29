<?php

declare(strict_types=1);

namespace App\Modules\Demo;

use App\Modules\Identity\Realm;
use Illuminate\Support\Facades\DB;

/**
 * LALAPAY_DEMO_OPEN: everybody may try the demo. Demo people sign in with one tap and without a code, and /demo asks for no key.
 * It works only for the made-up people of a demo, and it ends by itself as soon as the database has one company that is not a demo.
 */
final class OpenDemo
{
    /** An agent who signed in stays at work this long, so that one phone can be the player and the agent in turn. */
    public const AT_WORK_SECONDS = 1800;

    public static function on(): bool
    {
        return config('lalapay.demo') && config('lalapay.demo_open') && ! DB::table('tenants')->where('is_demo', false)->exists();
    }

    public static function person(?string $email): bool
    {
        return $email !== null && (str_ends_with($email, '.invalid') || $email === DemoWorld::ownAdmin()[0]) && self::on();
    }

    public static function user(Realm $realm, int $userId): bool
    {
        return config('lalapay.demo_open') && self::person(DB::table($realm->table())->where($realm->idColumn(), $userId)->value('email'));
    }

    /** @return list<array{name: string, role: string, login: string, password: string}> the people for one sign-in page */
    public static function people(Realm $realm, ?string $slug): array
    {
        $all = DemoWorld::accounts();
        [$own, $ownPassword] = DemoWorld::ownAdmin();
        $company = array_values(array_filter($all['companies'], static fn (array $c): bool => $c['slug'] === $slug))[0] ?? null;
        $people = match ($realm) {
            Realm::Saas => $all['admin'],
            Realm::Tenant => $company['staff'] ?? [],
            Realm::Agent => array_filter($company['agents'] ?? [], static fn (array $a): bool => $a['role'] === 'ACTIVE'),
        };

        return array_values(array_map(static fn (array $u): array => ['name' => $u['name'], 'role' => $realm === Realm::Agent ? 'Agent' : $u['role'], 'login' => $u['login'],
            'password' => $u['login'] === $own ? (string) $ownPassword : DemoWorld::password()], $people));
    }
}

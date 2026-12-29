<?php

declare(strict_types=1);

namespace App\Http\Office;

use App\Kernel\Http\In;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Identity\Realm;
use App\Modules\Organisation\People;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff and their rights: the same for a company and for the platform; who is signed in decides which. */
final class OfficePeople
{
    public function __construct(private People $people) {}

    public function list(): JsonResponse
    {
        $r = self::realm();

        return response()->json(['data' => ['people' => $this->people->list($r), 'roles' => $this->people->rolesWire($r), 'permissions' => $this->people->permissions($r)]]);
    }

    public function invite(Request $request): JsonResponse
    {
        $in = In::take($request, ['name' => 'required|string|min:2|max:120', 'email' => 'required|email|max:200', 'roles' => 'required|array|min:1|max:10', 'roles.*' => 'integer']);
        $id = $this->people->invite(self::realm(), $in['name'], $in['email'], array_map(intval(...), $in['roles']));

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function roles(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['roles' => 'required|array|min:1|max:10', 'roles.*' => 'integer']);
        $this->people->setRoles(self::realm(), $id, array_map(intval(...), $in['roles']));

        return $this->list();
    }

    public function exception(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['permission' => 'required|string|max:100', 'effect' => 'nullable|in:ALLOW,DENY', 'reason' => 'required|string|min:5|max:500']);
        $this->people->exception(self::realm(), $id, $in['permission'], $in['effect'], $in['reason']);

        return $this->list();
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['active' => 'required|boolean', 'reason' => 'required|string|min:5|max:500']);
        $this->people->setActive(self::realm(), $id, (bool) $in['active'], $in['reason']);

        return $this->list();
    }

    public function resetMfa(Request $request, int $id): JsonResponse
    {
        $this->people->resetMfa(self::realm(), $id, In::take($request, ['reason' => 'required|string|min:5|max:500'])['reason']);

        return $this->list();
    }

    public function saveRole(Request $request, ?int $id = null): JsonResponse
    {
        $in = In::take($request, ['name' => 'required|string|min:2|max:60', 'permissions' => 'present|array|max:300', 'permissions.*' => 'string|max:100', 'active' => 'nullable|boolean']);
        $this->people->saveRole(self::realm(), $id, $in['name'], $in['permissions'] ?? [], (bool) ($in['active'] ?? true));

        return $this->list();
    }

    private static function realm(): Realm
    {
        return Realm::from(Ctx::actor()->realm);
    }
}

<?php

declare(strict_types=1);

namespace App\Http;

use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Notify\Preferences;
use App\Modules\Realtime\Realtime;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The bell: the same for agents and staff. */
final class Notices
{
    public function list(Request $request): JsonResponse
    {
        $page = Page::of($this->mine(), $request, static fn (object $n): array => ['id' => (int) $n->id, 'type' => $n->type, 'severity' => $n->severity, 'title' => $n->title, 'body' => $n->body, 'link' => $n->link, 'read' => $n->read_at !== null, 'at' => Ref::iso($n->created_at)]);
        $page['meta']['unread'] = $this->mine()->whereNull('read_at')->count();

        return response()->json($page);
    }

    public function read(Request $request): JsonResponse
    {
        $in = In::take($request, ['ids' => 'nullable|array|max:100', 'ids.*' => 'integer']);
        $this->mine()->whereNull('read_at')->when($in['ids'] !== null, static fn ($q) => $q->whereIn('id', $in['ids']))->update(['read_at' => DB::raw('now()')]);

        return response()->json(['data' => ['unread' => $this->mine()->whereNull('read_at')->count()]]);
    }

    public function preferences(): JsonResponse
    {
        return response()->json(['data' => Preferences::list(Ctx::actor()->realm, (int) Ctx::actor()->id)]);
    }

    public function setPreference(Request $request): JsonResponse
    {
        $in = In::take($request, ['type' => 'required|string|max:60', 'channel' => 'required|string|max:20', 'on' => 'required|boolean']);
        Preferences::set(Ctx::actor()->realm, (int) Ctx::actor()->id, $in['type'], $in['channel'], (bool) $in['on']);

        return $this->preferences();
    }

    /** The live connection asks whether this person may listen to a channel. */
    public function channel(Request $request): JsonResponse
    {
        $in = In::take($request, ['socket_id' => ['required', 'regex:/^\d+\.\d+$/'], 'channel_name' => 'required|string|max:100']);
        if (! Realtime::mayListen($in['channel_name'])) {
            return response()->json(['message' => 'no'], 403);
        }
        $c = config('broadcasting.connections.reverb');

        return response()->json(['auth' => $c['key'].':'.hash_hmac('sha256', $in['socket_id'].':'.$in['channel_name'], (string) $c['secret'])]);
    }

    private function mine(): Builder
    {
        $a = Ctx::actor();

        return DB::table('in_app_notifications')->where(['recipient_realm' => $a->realm, 'recipient_id' => $a->id])->when(Ctx::tenantOrNull() !== null, static fn ($q) => $q->where('tenant_id', Ctx::tenant()));
    }
}

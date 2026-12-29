<?php

declare(strict_types=1);

namespace App\Http\Ops;

use App\Kernel\Errors\DomainError;
use App\Kernel\Security\SecretStore;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Notify\Telegram;
use App\Modules\Ops\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Doors for machines: monitoring and Telegram. */
final class OpsController
{
    public function ready(): JsonResponse
    {
        DB::select('SELECT 1');

        return response()->json(['ready' => true]);
    }

    public function deep(Request $request, Health $health): JsonResponse
    {
        self::key($request);

        return response()->json($health->deep());
    }

    /** Plain numbers for a monitoring service. */
    public function metrics(Request $request, Health $health): Response
    {
        self::key($request);
        $d = $health->deep();
        $out = '';
        foreach ($d['counts'] as $k => $v) {
            $out .= "lalapay_$k $v\n";
        }
        foreach ($d['jobs'] as $j) {
            $out .= 'lalapay_job_late{job="'.$j['name'].'"} '.($j['late'] ? 1 : 0)."\n";
        }

        return response($out, 200, ['Content-Type' => 'text/plain; version=0.0.4']);
    }

    public function telegram(Request $request, SecretStore $secrets, Telegram $telegram, string $key): JsonResponse
    {
        $s = DB::table('tenant_settings')->where('telegram_webhook_key', $key)->first() ?? throw DomainError::notFound();
        if ($s->telegram_webhook_secret_ref === null || ! hash_equals($secrets->get($s->telegram_webhook_secret_ref), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            throw DomainError::notFound();
        }
        Ctx::as((int) $s->tenant_id, static fn () => $telegram->incoming((array) $request->json()->all()), Actor::system());

        return response()->json(['ok' => true]);
    }

    private static function key(Request $request): void
    {
        $key = (string) config('lalapay.internal_key');
        if (strlen($key) < 16 || ! hash_equals($key, (string) $request->bearerToken())) {
            throw DomainError::notFound();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The convenience half of idempotency: the same key gives the same answer for a day.
 * Losing a row here can never repeat a money effect; the permanent unique keys in the database do that work.
 */
final class Idempotent
{
    public function handle(Request $request, Closure $next, string $operation): Response
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '') {
            throw new DomainError('IDEMPOTENCY_KEY_REQUIRED');
        }
        if (strlen($key) > 128) {
            throw DomainError::validation(['Idempotency-Key' => 'LENGTH']);
        }
        [$realm, $scope] = $this->scope($request);
        $file = $request->file('file');
        $hash = Ref::hash([$request->method(), $request->path(), $file === null ? $request->getContent() : (string) hash_file('sha256', $file->getRealPath())]);
        $row = ['scope_realm' => $realm, 'scope_id' => $scope, 'operation_type' => $operation, 'idempotency_key' => $key];

        $claimed = DB::selectOne(<<<'SQL'
            INSERT INTO idempotency_records (tenant_id, scope_realm, scope_id, operation_type, idempotency_key, request_hash, expires_at)
            VALUES (?,?,?,?,?,?, now() + interval '24 hours')
            ON CONFLICT ON CONSTRAINT ux_idem DO UPDATE SET request_hash = excluded.request_hash, response_status = NULL, response_body = NULL,
                expires_at = excluded.expires_at, created_at = now()
              WHERE idempotency_records.expires_at < now()
                 OR (idempotency_records.response_status IS NULL AND idempotency_records.request_hash = excluded.request_hash
                     AND idempotency_records.created_at < now() - interval '60 seconds')
            RETURNING id
            SQL, [Ctx::tenantOrNull(), $realm, $scope, $operation, $key, $hash]);

        if ($claimed === null) {
            return $this->replay($row, $hash);
        }
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            DB::table('idempotency_records')->where('id', $claimed->id)->delete();
            throw $e;
        }
        // Errors of the controller arrive here as finished answers. A refusal that a repeat could change is not remembered.
        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getContent(), true);
        if ($status >= 500 || in_array($status, [401, 403, 429], true) || ($status >= 400 && ($body['retryable'] ?? false) === true)) {
            DB::table('idempotency_records')->where('id', $claimed->id)->delete();
        } else {
            $this->remember((int) $claimed->id, $status, $body);
        }

        return $response;
    }

    /** @param array<string, string> $row */
    private function replay(array $row, string $hash): Response
    {
        $old = DB::table('idempotency_records')->where($row)->first() ?? throw new DomainError('PROCESSING_IN_PROGRESS');
        if ($old->request_hash !== $hash) {
            throw new DomainError('IDEMPOTENCY_PAYLOAD_MISMATCH');
        }
        if ($old->response_status === null) {
            throw new DomainError('PROCESSING_IN_PROGRESS');
        }
        $sealed = json_decode((string) $old->response_body, true);

        return response()->json(json_decode(Crypt::decryptString($sealed['sealed']), true), (int) $old->response_status, ['Idempotent-Replay' => 'true']);
    }

    private function remember(int $id, int $status, mixed $body): void
    {
        DB::table('idempotency_records')->where('id', $id)->update([
            'response_status' => $status,
            'response_body' => json_encode(['sealed' => Crypt::encryptString((string) json_encode($body))]),
        ]);
    }

    /** @return array{string, string} */
    private function scope(Request $request): array
    {
        $actor = Ctx::actor();

        return match ($actor->realm) {
            'PROVIDER' => ['PROVIDER', 'root:'.$request->attributes->get('credential_root')],
            'PLAYER' => ['IFRAME', 'session:'.$actor->sessionId],
            'AGENT' => ['AGENT', (string) $actor->id],
            'TENANT' => ['TENANT_USER', (string) $actor->id],
            'SAAS' => ['SAAS_USER', (string) $actor->id],
            default => throw new DomainError('UNAUTHENTICATED'),
        };
    }
}

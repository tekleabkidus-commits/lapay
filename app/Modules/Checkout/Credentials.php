<?php

declare(strict_types=1);

namespace App\Modules\Checkout;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\SecretStore;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Keys the betting site signs its requests with. The secret is shown once and never again. */
final class Credentials
{
    public function __construct(private SecretStore $secrets, private CheckoutSessions $sessions) {}

    /** @return array{key_id: string, secret: string} */
    public function issue(int $integrationId, ?int $replaces = null): array
    {
        T::find('tenant_provider_integrations', $integrationId);
        $secret = 'lps_'.bin2hex(random_bytes(32));
        $keyId = 'lpk_'.strtolower((string) Str::ulid());
        Tx::run(function () use ($integrationId, $replaces, $secret, $keyId): void {
            if ($replaces !== null) {
                $old = T::lock('api_credentials', $replaces);
                if ($old->status !== 'ACTIVE' || $old->overlap_until !== null || (int) $old->integration_id !== $integrationId) {
                    throw DomainError::because('INVALID_STATE_TRANSITION', 'This key was already replaced.');
                }
                T::q('api_credentials')->where('id', $old->id)->update(['overlap_until' => DB::raw("now() + interval '15 minutes'")]);
            }
            $id = T::insert('api_credentials', ['integration_id' => $integrationId, 'credential_type' => 'HMAC_KEY', 'key_ref' => $this->secrets->put('api', $secret), 'public_key_id' => $keyId, 'rotated_from_id' => $replaces, 'created_by' => Ctx::actor()->id]);
            Trail::audit($replaces === null ? 'credential.created' : 'credential.rotated', 'api_credentials', $id, null, ['key_id' => $keyId]);
        });

        return ['key_id' => $keyId, 'secret' => $secret];
    }

    public function revoke(int $id): void
    {
        Tx::run(function () use ($id): void {
            $c = T::lock('api_credentials', $id);
            if ($c->status !== 'ACTIVE') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $c->status]);
            }
            T::q('api_credentials')->where('id', $id)->update(['status' => 'REVOKED', 'revoked_at' => DB::raw('now()'), 'revoked_by' => Ctx::actor()->id]);
            foreach (T::q('checkout_sessions')->where(['api_credential_id' => $id, 'status' => 'ACTIVE'])->pluck('id') as $session) {
                $this->sessions->close((int) $session, 'KEY');
            }
            Trail::audit('credential.revoked', 'api_credentials', $id, null, ['key_id' => $c->public_key_id]);
        });
    }

    /** @return list<array<string, mixed>> */
    public static function list(?int $integrationId = null): array
    {
        return T::q('api_credentials')->when($integrationId !== null, static fn ($q) => $q->where('integration_id', $integrationId))->orderByDesc('id')->get()
            ->map(static fn (object $c): array => ['id' => (int) $c->id, 'key_id' => $c->public_key_id, 'integration_id' => (int) $c->integration_id, 'status' => $c->status === 'ACTIVE' && $c->overlap_until !== null ? (strtotime($c->overlap_until) > time() ? 'ENDING' : 'REPLACED') : $c->status,
                'works_until' => Ref::iso($c->overlap_until), 'created_at' => Ref::iso($c->created_at), 'revoked_at' => Ref::iso($c->revoked_at)])->all();
    }

    /** Before any company is known: the key says whose it is. */
    public static function active(string $keyId): ?object
    {
        return DB::table('api_credentials')->where(['public_key_id' => $keyId, 'status' => 'ACTIVE'])->whereRaw('(overlap_until IS NULL OR overlap_until > now()) AND (expires_at IS NULL OR expires_at > now())')->first();
    }
}

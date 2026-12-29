<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\SecretStore;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use App\Modules\Providers\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Where the results of a betting site go, and the secret they are signed with. */
final class ResultAddress
{
    public function __construct(private SecretStore $secrets, private ResultSender $sender, private Integrations $integrations) {}

    /** The new secret is shown once. The old one signs beside it for a day. */
    public function newSecret(int $integrationId): string
    {
        $this->standard($integrationId);
        $secret = 'res_'.bin2hex(random_bytes(24));
        Tx::run(function () use ($integrationId, $secret): void {
            $config = T::json(T::lock('tenant_provider_integrations', $integrationId)->endpoint_config);
            if (isset($config['result_secret_ref'])) {
                $config['result_secret_old_ref'] = $config['result_secret_ref'];
                $config['result_secret_old_until'] = time() + 86400;
            }
            $config['result_secret_ref'] = $this->secrets->put('result', $secret);
            $this->save($integrationId, $config);
            Trail::audit('integration.result_secret_changed', 'tenant_provider_integrations', $integrationId);
        });

        return $secret;
    }

    /**
     * The address is saved only when the server there answers two test messages well: OK to a right signature, and anything else
     * to a wrong one. An address that accepts everything would let a stranger add money to players.
     */
    public function change(int $integrationId, ?string $url): void
    {
        $i = $this->standard($integrationId);
        if ($url === null) {
            if ($i->environment !== 'SANDBOX') {
                throw DomainError::validation(['url' => 'REQUIRED']);
            }
        } else {
            if (! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false || strlen($url) > 500) {
                throw DomainError::validation(['url' => 'HTTPS']);
            }
            $this->test($integrationId, $url);
            $this->integrations->recordHealth($integrationId, true);
        }
        Tx::run(function () use ($integrationId, $url): void {
            $config = T::json(T::lock('tenant_provider_integrations', $integrationId)->endpoint_config);
            $before = $config['result_url'] ?? null;
            unset($config['result_url']);
            $this->save($integrationId, $config + ($url === null ? [] : ['result_url' => $url]));
            Trail::audit('integration.result_address_changed', 'tenant_provider_integrations', $integrationId, ['url' => $before], ['url' => $url]);
        });
    }

    private function test(int $integrationId, string $url): void
    {
        Tx::assertOutside('A test message');
        $config = ['result_url' => $url] + T::json($this->integrations->get($integrationId)->endpoint_config);
        $message = static fn (): array => ['message_id' => 'msg_test_'.strtolower((string) Str::ulid()), 'version' => 1, 'type' => 'test', 'result' => 'SUCCESS', 'reason' => null, 'decided_at' => Ref::iso(now()->toIso8601String())];
        [$status, $body] = $this->sender->send($integrationId, $config, $message(), 10);
        if (StandardAdapter::understand($status, $body, '')->kind !== 'SUCCESS') {
            throw DomainError::validation(['url' => 'NOT_OK'], $status === 0 ? 'We got no answer from this address.' : "The test message got the answer HTTP $status. We need HTTP 200 and {\"status\":\"OK\"}.");
        }
        [$status, $body] = $this->sender->send($integrationId, $config, $message(), 10, 1, true);
        if (StandardAdapter::understand($status, $body, '')->kind === 'SUCCESS') {
            throw DomainError::validation(['url' => 'SIGNATURE_NOT_CHECKED'], 'Your server said OK to a message with a wrong signature. Check X-Signature first, and answer 401 when it is wrong.');
        }
    }

    private function standard(int $integrationId): object
    {
        $i = $this->integrations->get($integrationId);
        if (! Integrations::tellsResults($i)) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'Only the standard connection sends results.');
        }

        return $i;
    }

    /** @param array<string, mixed> $config */
    private function save(int $integrationId, array $config): void
    {
        T::q('tenant_provider_integrations')->where('id', $integrationId)->update(['endpoint_config' => json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'updated_at' => DB::raw('now()')]);
    }
}

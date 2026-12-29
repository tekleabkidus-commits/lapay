<?php

declare(strict_types=1);

namespace App\Http\Provider;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Security\SecretStore;
use App\Kernel\Security\Vault;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Checkout\Credentials;
use App\Modules\Views\ProviderView;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Checks the signature of a betting site and writes the request log its developers can read. */
final class SignedByKey
{
    public function __construct(private SecretStore $secrets) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ts = (string) $request->header('X-LalaPay-Timestamp');
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
            throw DomainError::because('BAD_REQUEST', 'X-LalaPay-Timestamp must be the current time, at most 300 seconds away');
        }
        $c = Credentials::active((string) $request->header('X-LalaPay-Key-Id')) ?? throw DomainError::because('UNAUTHENTICATED', 'key');
        $query = (string) $request->server('QUERY_STRING');
        $text = implode("\n", [$request->method(), $request->getPathInfo().($query === '' ? '' : '?'.$query), $ts, hash('sha256', $request->getContent())]);
        Ctx::get()->begin((int) $c->tenant_id, new Actor('PROVIDER', (int) $c->id));
        if (! hash_equals(hash_hmac('sha256', $text, $this->secrets->get($c->key_ref)), strtolower((string) $request->header('X-LalaPay-Signature')))) {
            Trail::security('api_signature_invalid', 'api_credentials', (int) $c->id);
            throw DomainError::because('UNAUTHENTICATED', 'signature');
        }
        if (in_array(DB::table('tenants')->where('id', $c->tenant_id)->value('status'), ['TERMINATED', 'PENDING'], true)) {
            throw DomainError::because('FORBIDDEN', 'company not active');
        }
        $request->attributes->set('credential', $c);
        $request->attributes->set('credential_root', ProviderView::family($c)[0]);
        $start = hrtime(true);
        try {
            $response = $next($request);
            $this->log($request, $c, $response->getStatusCode(), json_decode((string) $response->getContent(), true), $start);

            return $response;
        } catch (DomainError $e) {
            $this->log($request, $c, $e->status(), $e->envelope(Ctx::correlation()), $start);
            throw $e;
        }
    }

    private function log(Request $request, object $c, int $status, mixed $response, int $start): void
    {
        $body = $request->json()->all();
        if (is_array($body['pictures'] ?? null)) {
            $body['pictures'] = '('.count($body['pictures']).' pictures)';
        }
        if (isset($body['destination']['account_number'])) {
            $body['destination']['account_number'] = Vault::mask((string) $body['destination']['account_number']);
        }
        if (is_array($response) && isset($response['session']['token'])) {
            $response['session']['token'] = '(hidden)';
            $response['session']['embed_url'] = '(hidden)';
        }
        if (is_array($response) && isset($response['rows'])) {
            $response['rows'] = '('.count($response['rows']).' rows)';
        }
        if (is_array($response['data'] ?? null) && array_is_list($response['data'])) {
            $response['data'] = '('.count($response['data']).' rows)';
        }
        DB::table('api_logs')->insert(['tenant_id' => $c->tenant_id, 'integration_id' => $c->integration_id, 'direction' => 'INBOUND', 'surface' => $request->method().' '.$request->getRequestUri(), 'status_code' => $status, 'duration_ms' => (int) ((hrtime(true) - $start) / 1e6),
            'request' => json_encode($body), 'response' => json_encode($response), 'correlation_id' => Ctx::correlation()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Modules\Providers\ProviderAdapter;
use App\Modules\Providers\ProviderCall;
use App\Modules\Providers\ProviderResult;

/**
 * The standard connection. The betting site changes the player's balance itself: it takes the money before a withdrawal starts, and
 * it adds the money after a deposit came. We never ask it to hold or move anything. We tell it the result, once per order, and
 * repeat the same message until it answers {"status":"OK"}.
 */
final class StandardAdapter implements ProviderAdapter
{
    public function __construct(private ResultSender $sender) {}

    /** The site has no question for this. Integrations::knownPlayer answers from the players it sent us before. */
    public function lookupPlayer(ProviderCall $call): ?array
    {
        return null;
    }

    public function creditPlayer(ProviderCall $call): ProviderResult
    {
        return $this->tell($call);
    }

    /** The site took the money from the player before it sent the withdrawal to us, so there is nothing to ask. */
    public function holdWithdrawal(ProviderCall $call): ProviderResult
    {
        return ProviderResult::takenBefore('SITE:'.$call->reference);
    }

    public function confirmWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->tell($call);
    }

    public function releaseWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->tell($call);
    }

    public function refundWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->tell($call);
    }

    public function reportPaymentResult(ProviderCall $call): ProviderResult
    {
        return $this->tell($call);
    }

    /** Never used: sending the same message again is safe, so nothing has to be looked up. */
    public function getTransactionStatus(ProviderCall $call): ProviderResult
    {
        return ProviderResult::ambiguous('NOT_SUPPORTED');
    }

    private function tell(ProviderCall $call): ProviderResult
    {
        [$status, $body] = $this->sender->send($call->integrationId, $call->config, $call->message, $call->timeoutSeconds, $call->attempt);

        return self::understand($status, $body, (string) $call->message['message_id']);
    }

    /** Only a clear yes or a clear no counts. Everything else means: ask again. */
    public static function understand(int $status, string $body, string $messageId): ProviderResult
    {
        $a = $status === 200 ? json_decode($body, true) : null;
        $said = is_array($a) && is_string($a['status'] ?? null) ? strtoupper($a['status']) : '';
        if ($said === 'OK') {
            $ref = $a['transaction_id'] ?? null;

            return ProviderResult::success(is_string($ref) && preg_match('/^[\x21-\x7e]{1,100}$/', $ref) === 1 ? $ref : $messageId);
        }
        if ($said === 'REFUSED') {
            $why = is_string($a['reason'] ?? null) ? substr((string) preg_replace('/[^A-Z0-9_]/', '', strtoupper($a['reason'])), 0, 40) : '';

            return ProviderResult::failed('SITE_REFUSED'.($why === '' ? '' : ':'.$why));
        }

        return ProviderResult::ambiguous(match (true) {
            $status === 0 => 'NO_ANSWER', $status === 200 => 'ANSWER_NOT_UNDERSTOOD', default => 'HTTP_'.$status
        });
    }
}

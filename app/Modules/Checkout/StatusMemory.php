<?php

declare(strict_types=1);

namespace App\Modules\Checkout;

use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * The last answer to "how is my payment?", so a waiting player can ask often without a question to the database.
 *
 * It only informs; nothing about money is ever decided from it. Every change of a payment gives its session a new mark after the
 * commit, and an answer counts only together with the mark that was there before it was read. So an old answer can never come back
 * after a change. If a process dies between the commit and the mark, the answer ends by itself after SECONDS.
 */
final class StatusMemory
{
    public const SECONDS = 30;

    /** For reading only, a page can be opened for two days. See CheckoutSessions::byToken. */
    private const PAGE_SECONDS = 172800;

    public static function answerKey(string $token): string
    {
        return 'status:'.hash('sha256', $token);
    }

    public static function markKey(int $sessionId): string
    {
        return 'status-mark:'.$sessionId;
    }

    /** Ask for it BEFORE reading the payment. */
    public static function mark(int $sessionId): int
    {
        return (int) Cache::get(self::markKey($sessionId), 0);
    }

    /** Called after the commit of every change. It must never disturb the change itself. */
    public static function changed(int $sessionId): void
    {
        try {
            Cache::put(self::markKey($sessionId), random_int(1, PHP_INT_MAX), 3600);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array{kind: string, state: string, changed: int, ends: ?int}  $pace
     */
    public static function keep(object $session, string $token, int $mark, array $answer, array $pace): void
    {
        $until = strtotime($session->created_at) + self::PAGE_SECONDS;
        if ($until - time() <= self::SECONDS) {
            return;
        }
        // The answer can hold an account number, so it is sealed like every other copy of one.
        Cache::put(self::answerKey($token), json_encode(['tenant' => (int) $session->tenant_id, 'player' => (int) $session->player_ref_id, 'session' => (int) $session->id, 'mark' => $mark,
            'sealed' => Crypt::encryptString(json_encode([$answer, $pace], JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR), self::SECONDS);
    }

    /** @return array{tenant: int, player: int, session: int, mark: int, sealed: string}|null only while nothing has changed */
    public static function recall(string $token): ?array
    {
        $kept = Cache::get(self::answerKey($token));
        if (! is_string($kept)) {
            return null;
        }
        $k = json_decode($kept, true);

        return self::mark($k['session']) === $k['mark'] ? $k : null;
    }

    /**
     * @param  array{sealed: string}  $kept
     * @return array<string, mixed>
     */
    public static function open(array $kept, StringEncrypter $crypt): array
    {
        [$answer, $pace] = json_decode($crypt->decryptString($kept['sealed']), true);

        return self::now($answer, $pace);
    }

    /**
     * Adds what depends on the clock.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{kind: string, state: string, changed: int, ends: ?int}  $pace
     * @return array<string, mixed>
     */
    public static function now(array $answer, array $pace): array
    {
        return $answer + ['server_time' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'), 'poll_after' => self::pace($pace['kind'], $pace['state'], $answer['final'], time() - $pace['changed'], $pace['ends'] === null ? null : $pace['ends'] - time())];
    }

    /**
     * Seconds until it is worth asking again: soon where a machine answers, later where a person has to look, and seldom while only
     * the player can do something.
     */
    public static function pace(string $kind, string $state, bool $final, int $age, ?int $endsIn): int
    {
        if ($final) {
            return 60;
        }
        if ($state === 'AWAITING_PAYMENT') {
            return max(3, min(30, ($endsIn ?? 30) + 2));
        }
        $person = $state === 'PAYMENT_SUBMITTED' || ($kind === 'WITHDRAWAL' && in_array($state, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED', 'PROCESSING', 'FROZEN_FOR_REVIEW', 'EXCEPTION_REVIEW'], true));

        return match (true) {
            ! $person && $age < 60 => 3,
            $age < 60 => 5,
            $age < 300 => 8,
            $age < 900 => 15,
            default => 30,
        };
    }
}

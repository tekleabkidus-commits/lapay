<?php

declare(strict_types=1);

namespace App\Modules\Providers;

/**
 * What a betting company's wallet must be able to do. An adapter makes one attempt, never retries, never touches our tables,
 * and answers AMBIGUOUS whenever it is not certain. Real providers are added by writing one of these. A connection that only wants
 * to be told the result (Standard\StandardAdapter) also has reportPaymentResult.
 */
interface ProviderAdapter
{
    /** @return array{player_id: string, display_name: string}|null null = no such player */
    public function lookupPlayer(ProviderCall $call): ?array;

    public function creditPlayer(ProviderCall $call): ProviderResult;

    public function holdWithdrawal(ProviderCall $call): ProviderResult;

    public function confirmWithdrawal(ProviderCall $call): ProviderResult;

    public function releaseWithdrawal(ProviderCall $call): ProviderResult;

    public function refundWithdrawal(ProviderCall $call): ProviderResult;

    /** The outcome of an earlier operation, found by our reference and key. NOT_FOUND is its own answer. */
    public function getTransactionStatus(ProviderCall $call): ProviderResult;
}

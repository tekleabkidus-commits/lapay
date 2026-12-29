<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tests\Http;
use Tests\TestCase;
use Tests\World;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function etb(string $a): array
{
    return ['amount' => $a, 'currency' => 'ETB'];
}

/** Opens a session as the betting site does and returns the player's secret. */
function playerToken(World $w, string $direction = 'DEPOSIT', string $amount = '1000.00'): string
{
    return Http::provider($w, 'POST', '/v1/checkout-sessions', ['direction' => $direction, 'player' => ['provider_player_id' => $w->playerId, 'display_name' => 'Abebe Kebede'], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb($amount)]], (string) Str::uuid())
        ->assertStatus(201)->json('session.token');
}

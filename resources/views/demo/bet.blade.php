@extends('demo.layout')
@section('main')
@php($c = preg_match('/^#[0-9a-f]{6}$/i', (string) $brand['primary_color']) ? $brand['primary_color'] : '#0f5c4d')
<div style="--brand: {{ $c }}; --onbrand: #fff">
<header class="bg-brand text-onbrand"><div class="max-w-5xl mx-auto px-4 py-3 flex flex-wrap items-center gap-4"><b class="text-xl me-auto">{{ $title }}</b>
<form method="post" action="/demo/bet/{{ $slug }}/player" class="flex items-center gap-2"><label for="who" class="text-sm">Player</label><select id="who" name="player" class="field !w-auto !min-h-10 !py-1" data-send>@foreach ($players as $k => $n)<option value="{{ $k }}" @selected($k === $player)>{{ $n }}</option>@endforeach</select><noscript><button class="underline">OK</button></noscript></form>
<p class="num"><span class="text-sm">Balance</span> <b class="text-lg">{{ number_format((float) ($wallet->balance ?? 0), 2) }} {{ $currency }}</b>@if ((float) ($wallet->held ?? 0) > 0)<span class="text-sm"> + {{ number_format((float) $wallet->held, 2) }} held</span>@endif</p></div></header>
<main class="max-w-5xl mx-auto p-4 grid gap-6 lg:grid-cols-[minmax(0,1fr)_24rem] items-start">
<section class="space-y-3 max-lg:order-2"><p class="bg-infobg text-info rounded-lg p-3">This is a pretend betting site. Only the cashier works.@if ($open) An agent must be at work to take a payment: <a class="underline font-semibold" href="/agents/{{ $slug }}/" target="_blank">open the agent app</a>, sign in with one tap, and come back here. The agent then stays at work for 30 minutes.@endif</p><h1 class="text-xl font-semibold">Football today</h1>
<div class="bg-card border border-line rounded-xl divide-y divide-line">@foreach ([['Saint George', 'Ethiopian Coffee', '1.85', '3.10', '4.20'], ['Fasil Kenema', 'Adama City', '2.05', '2.95', '3.60'], ['Hawassa City', 'Bahir Dar Kenema', '2.60', '2.80', '2.75'], ['Sidama Coffee', 'Dire Dawa City', '1.95', '3.00', '3.90']] as $m)
<div class="p-3 flex flex-wrap items-center gap-3"><span class="me-auto">{{ $m[0] }} – {{ $m[1] }}</span><span class="flex gap-1.5">@foreach (array_slice($m, 2) as $o)<span class="num bg-raise rounded-md px-3 py-1.5">{{ $o }}</span>@endforeach</span></div>@endforeach</div>
<h2 class="text-xl font-semibold pt-3">Your payments</h2><div class="bg-card border border-line rounded-xl overflow-hidden"><table class="tbl"><thead><tr><th scope="col">Number</th><th scope="col">Kind</th><th scope="col" class="r">Amount</th><th scope="col">Status</th></tr></thead><tbody>
@forelse ($rows as $r)<tr><td data-label="Number"><span class="any">{{ $r['public_ref'] }}</span></td><td data-label="Kind">{{ $r['direction'] === 'DEPOSIT' ? 'Deposit' : 'Withdrawal' }}</td><td class="r num" data-label="Amount">{{ number_format((float) ($r['confirmed_amount']['amount'] ?? $r['requested_amount']['amount']), 2) }}</td><td data-label="Status">{{ ucfirst(strtolower(str_replace('_', ' ', $r['status']))) }}</td></tr>@empty<tr><td colspan="4" class="text-soft">None yet.</td></tr>@endforelse</tbody></table></div></section>
<section class="bg-card border border-line rounded-xl p-5 space-y-4" aria-label="Cashier">
@if ($window)
<div class="flex justify-between items-center"><h2 class="text-xl font-semibold">Cashier</h2><a href="/demo/bet/{{ $slug }}" class="underline underline-offset-4">Close</a></div>
<iframe id="lalapay" title="Payment" allow="clipboard-write" src="{{ $window }}" class="block w-full border-0 min-h-[30rem]" data-back="/demo/bet/{{ $slug }}"></iframe>
@else
<h2 class="text-xl font-semibold">Cashier</h2>
@if ($problem)<p role="alert" class="bg-badbg text-bad rounded-lg p-3">{{ $problem }}</p>@endif
<form method="post" action="/demo/bet/{{ $slug }}" class="space-y-4"><label class="block"><span class="font-medium">Amount ({{ $currency }})</span><input class="field mt-1.5 num" name="amount" inputmode="decimal" required placeholder="500.00"></label><div class="grid grid-cols-2 gap-3"><button class="go big" name="direction" value="DEPOSIT">Deposit</button><button class="go big plain" name="direction" value="WITHDRAWAL">Withdraw</button></div></form>
@endif</section></main></div>
@endsection

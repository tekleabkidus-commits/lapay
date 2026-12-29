@extends('demo.layout')
@section('main')
<main class="max-w-5xl mx-auto p-4 sm:p-8 space-y-8" data-reload="{{ $left }}">
<header><h1 class="text-3xl font-semibold tracking-tight">Demo sign-ins</h1><p class="text-soft mt-1">Nothing here is real money.</p></header>
<section class="bg-card border border-line rounded-xl p-5 flex flex-wrap gap-x-8 gap-y-3 items-center"><p>Password for everybody: <code class="select-all font-semibold bg-raise rounded px-2 py-1">{{ $password }}</code></p><p class="text-soft">{{ $open ? 'No codes are needed. Every sign-in page has a button for each person.' : 'The 6-digit codes change every 30 seconds. This page loads new ones by itself.' }}</p></section>
@php($row = static fn (array $u) => $u)
@foreach ($world['companies'] as $c)
<section class="space-y-3"><div class="flex flex-wrap items-baseline gap-x-4 gap-y-1"><h2 class="text-xl font-semibold me-auto">{{ $c['name'] }}</h2>
@if ($c['status'] === 'ACTIVE')<a class="go" href="/demo/bet/{{ $c['slug'] }}" target="_blank">Open the betting site</a>@endif
<a class="go plain" href="/agents/{{ $c['slug'] }}/" target="_blank">Agent app</a><a class="go plain" href="/office/{{ $c['slug'] }}/" target="_blank">Office</a><a class="go plain" href="/developers/c/{{ $c['slug'] }}" target="_blank">Developer tools</a></div>
@if (! $c['limits'])<p class="bg-warnbg text-warn rounded-lg p-3">This company has not set its limits yet. Sign in to its office as the owner to see the pop-up. After that, activate the company in the Lala Pay administration.</p>@elseif ($c['slug'] === 'testsport')<p class="text-soft">A robot works here as an agent and plays a payment every 10 minutes. Best for the developer tools and the charts.</p>@else<p class="text-soft">Best for trying payments yourself: sign in as an agent on your phone, then deposit on the betting site.</p>@endif
<div class="bg-card border border-line rounded-xl overflow-hidden grid lg:grid-cols-2 lg:divide-x divide-line">@include('demo.people', ['head' => 'Agents', 'people' => $c['agents']])@include('demo.people', ['head' => 'Office', 'people' => $c['staff']])</div></section>
@endforeach
<section class="space-y-3"><div class="flex flex-wrap items-baseline gap-4"><h2 class="text-xl font-semibold me-auto">Lala Pay administration</h2><a class="go" href="/admin/" target="_blank">Open</a></div><div class="bg-card border border-line rounded-xl overflow-hidden">@include('demo.people', ['head' => 'Lala Pay', 'people' => $world['admin']])</div>@if ($own[0])<p class="text-soft">{{ $own[0] }} has a password of its own{{ $open ? ': '.$own[1] : '.' }}</p>@endif</section>
<p class="text-soft">One browser can hold one agent, one office person and one administrator at the same time. For a second agent, use a private window or another phone.</p>
</main>
@endsection

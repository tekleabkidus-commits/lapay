@extends('site.layout')
@section('main')
<section class="wrap pt-10 lg:pt-16"><h1 class="h1 max-w-3xl">Your brand. Our agent system.</h1><p class="lead mt-5 max-w-2xl">Players see your name in the payment window, in the messages and in the agent app. Your people work in an office of their own.</p></section>
<section class="wrap pt-14"><dl class="grid md:grid-cols-2 gap-x-12">
@foreach ([['Rights for each person', 'You decide who may see, who may change and who may approve.'], ['Two people for large decisions', 'Taking balance from an agent or deciding a special case needs a second person.'], ['Your own limits', 'For each payment, each day, each agent and each player. You must set them before you start.'], ['Warnings about fraud', 'The same transaction number twice, unusual patterns, agents that are too slow. The system warns; your people decide.'], ['Find any payment in seconds', 'By number, by player or by agent, with the whole story of the payment.'], ['Stop button', 'Stop deposits, withdrawals, one bank or one agent with one press.'], ['Reports', 'Each payment, each agent, each day. Export them when you have the right.'], ['Fair work for agents', 'Agents who are fast and correct get more requests.']] as [$h, $t])
<div class="border-t border-line py-6"><dt class="text-lg font-semibold">{{ $h }}</dt><dd class="text-soft mt-1">{{ $t }}</dd></div>
@endforeach
</dl></section>
<section class="wrap pt-14 grid lg:grid-cols-2 gap-8"><h2 class="h2">Connect it in your way</h2><div class="text-lg space-y-4"><p>A small API, one payment window, and a test company where every problem can be tried before real players see it.</p><p class="flex flex-wrap gap-3 pt-2"><a class="go big" href="/contact?topic=operator">Talk to us</a><a class="go big plain" href="/developers">For your programmers</a></p></div></section>
@if (config('lalapay.website.show_pricing'))
<section class="wrap pt-14"><h2 class="h2">Prices</h2><p class="lead mt-3">Ask us for a price that fits the size of your company.</p></section>
@endif
@endsection

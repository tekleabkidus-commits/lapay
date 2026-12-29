@extends('site.layout')
@section('main')
<section class="wrap pt-10 lg:pt-16"><h1 class="h1 max-w-3xl">Built so that a mistake cannot hide.</h1></section>
<section class="wrap pt-12"><dl>
@foreach ([['Money', 'Balances are never edited. They only move, and each move is a line that stays for ever. The database itself refuses to count the same payment twice.'], ['Access', 'Nobody can do anything until somebody gives them the right. Staff sign in with a password and a code from an app. Dangerous actions ask for the code again, and the most important ones need a second person.'], ['Separate companies', 'Each betting company has its own data, agents, reports and rules. No company can see another one.'], ['Players', 'We keep what is needed to make a payment, and no more. Account numbers are encrypted, and who looks at one is written down.'], ['Connections', 'Each betting system is tested before real use: repeated messages, lost answers and false signatures.'], ['Every step is recorded', 'Who changed what, when and why. This record cannot be changed.']] as [$h, $t])
<div class="grid md:grid-cols-[14rem_minmax(0,1fr)] gap-x-8 gap-y-1 border-t border-line py-7"><dt class="text-xl font-semibold">{{ $h }}</dt><dd class="text-lg max-w-2xl">{{ $t }}</dd></div>
@endforeach
@if (config('lalapay.website.show_legal_claims'))
<div class="grid md:grid-cols-[14rem_minmax(0,1fr)] gap-x-8 gap-y-1 border-t border-line py-7"><dt class="text-xl font-semibold">Outside checks</dt><dd class="text-lg max-w-2xl">Independent experts test the system.</dd></div>
@endif
</dl><p class="border-t border-line pt-7 text-lg">Did you find a weakness? <a class="underline underline-offset-4" href="/contact?topic=integration">Please tell us.</a></p></section>
@endsection

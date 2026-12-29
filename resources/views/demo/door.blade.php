@extends('demo.layout')
@section('main')
<main class="min-h-dvh grid place-items-center p-5"><form method="post" action="/demo" class="bg-card border border-line rounded-2xl p-7 w-full max-w-sm space-y-5"><h1 class="text-2xl font-semibold">Demo</h1>
<label class="block"><span class="font-medium">Demo key</span><input class="field mt-1.5" type="password" name="key" required autocomplete="current-password" autofocus><span class="text-sm text-soft">The value of LALAPAY_DEMO_KEY</span></label>
@if ($wrong)<p role="alert" class="bg-badbg text-bad rounded-lg p-3">This key is not right.</p>@endif<button class="go big w-full">Open</button></form></main>
@endsection

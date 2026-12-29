@extends('site.layout')
@section('main')
<section class="wrap pt-10 lg:pt-16 grid lg:grid-cols-2 gap-12">
<div><h1 class="h1">Talk to us</h1><p class="lead mt-5">Tell us what you need. A person reads every message.</p>
@if (config('lalapay.contact.email'))<p class="mt-6"><a class="underline underline-offset-4 text-lg" href="mailto:{{ config('lalapay.contact.email') }}">{{ config('lalapay.contact.email') }}</a></p>@endif
@if (config('lalapay.contact.phone'))<p class="mt-2"><a class="underline underline-offset-4 text-lg" href="tel:{{ config('lalapay.contact.phone') }}">{{ config('lalapay.contact.phone') }}</a></p>@endif</div>
<div class="bg-card border border-line rounded-2xl p-6 sm:p-8">
@if ($sent)
<div role="status"><h2 class="text-2xl font-semibold">Thank you</h2><p class="mt-2 text-lg">We have your message and will write to you by email.</p></div>
@else
@php($bad = static fn (string $f): string => in_array($f, $errors, true) ? 'aria-invalid=true aria-describedby='.$f.'-e' : '')
<form method="post" action="/contact" class="space-y-5">
@if ($errors)<p role="alert" class="bg-badbg text-bad rounded-lg p-3">Please look at the marked fields.</p>@endif
<label class="block"><span class="font-medium">Your name</span><input class="field mt-1.5" name="name" autocomplete="name" required minlength="2" maxlength="120" value="{{ $old['name'] ?? '' }}" {{ $bad('name') }}></label>
<label class="block"><span class="font-medium">Email</span><input class="field mt-1.5" type="email" name="email" autocomplete="email" required maxlength="200" value="{{ $old['email'] ?? '' }}" {{ $bad('email') }}>@if (in_array('email', $errors, true))<span id="email-e" class="text-bad text-sm">Please check the email address.</span>@endif</label>
<label class="block"><span class="font-medium">Company <span class="text-soft font-normal">(if you have one)</span></span><input class="field mt-1.5" name="company" autocomplete="organization" maxlength="120" value="{{ $old['company'] ?? '' }}"></label>
<label class="block"><span class="font-medium">What is it about?</span><select class="field mt-1.5" name="topic" required>@foreach (\App\Http\Site\Pages::TOPICS as $k => $l)<option value="{{ $k }}" @selected($topic === $k)>{{ $l }}</option>@endforeach</select></label>
<label class="block"><span class="font-medium">Message</span><textarea class="field mt-1.5" name="message" rows="5" required minlength="10" maxlength="4000" {{ $bad('message') }}>{{ $old['message'] ?? '' }}</textarea>@if (in_array('message', $errors, true))<span id="message-e" class="text-bad text-sm">Please write at least 10 letters.</span>@endif</label>
<div class="hidden" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>
<button class="go big w-full">Send</button><p class="text-sm text-soft">We use your name and email only to answer you.</p>
</form>
@endif
</div></section>
@endsection

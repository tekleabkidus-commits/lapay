@extends('site.layout')
@section('main')
<section class="wrap grid lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)] gap-12 items-center pt-10 pb-20 lg:pt-20">
  <div>
    <h1 class="h1">The payment rails behind Ethiopia's betting industry.</h1>
    <p class="lead mt-6">Lala Pay connects betting sites to checked payment agents. Players pay with Telebirr, CBE, M-Pesa or their bank, inside your own site and in your own brand.</p>
    <p class="mt-8 flex flex-wrap gap-3"><a class="go big" href="/contact?topic=demo">Book a demo</a><a class="go big plain" href="/developers">Read the guides</a></p>
  </div>
  <figure class="phone" aria-label="Example of the payment window: a player sees the agent account to pay to">
    <div class="flex justify-between items-center"><b class="text-lg">Your brand</b><span class="text-soft">Deposit</span></div>
    <p class="mt-5 text-soft">Send exactly</p><p class="text-4xl font-semibold num tracking-tight">500.00 <span class="text-xl">ETB</span></p>
    <dl class="mt-5 border-y border-line divide-y divide-line"><div class="flex justify-between py-3"><dt class="text-soft">With</dt><dd>Telebirr</dd></div><div class="flex justify-between py-3"><dt class="text-soft">To</dt><dd>Dawit H.</dd></div><div class="flex justify-between py-3"><dt class="text-soft">Number</dt><dd class="num font-semibold">0911 22 33 44</dd></div></dl>
    <p class="mt-5 text-soft">Transaction number from your message</p><p class="field mt-1.5 num" aria-hidden="true">CK47T9QX2M</p>
    <p class="go big w-full mt-4" aria-hidden="true">I have paid</p>
  </figure>
</section>
<section class="border-y border-line bg-card"><div class="wrap grid md:grid-cols-3 md:divide-x divide-line max-md:divide-y">
  @foreach ([['One integration, every bank', 'Add Lala Pay one time. New banks and wallets appear in the same window without new code on your side.'], ['Balance first', 'An agent pays in a balance before the first payment. The open risk is never larger than that balance.'], ['Checked, not believed', 'Every payment needs a transaction number. A number works one time. Every day the books are counted again from the start.']] as $i => [$h, $t])
  <div class="py-9 {{ $i ? 'md:ps-8' : '' }} {{ $i < 2 ? 'md:pe-8' : '' }}"><h2 class="text-xl font-semibold">{{ $h }}</h2><p class="mt-2 text-soft">{{ $t }}</p></div>
  @endforeach
</div></section>
<section class="wrap py-20 grid lg:grid-cols-2 gap-10"><h2 class="h2">You run the betting site. Agents move the money. Everybody sees the same numbers.</h2>
  <div class="space-y-5 text-lg"><p>Many players in Ethiopia pay a person, not a card terminal. That works well until there are fifty agents, three banks and a list in a chat group.</p><p>Lala Pay gives each request to the right agent, shows the player where to pay, and keeps a record that nobody can change later.</p><p><a class="underline underline-offset-4" href="/how-it-works">See a payment from start to end</a></p></div></section>
<section class="wrap"><div class="bg-brand text-onbrand rounded-2xl px-6 py-12 sm:px-12 flex flex-wrap items-center gap-6 justify-between"><h2 class="h2 max-w-xl">Starting in Ethiopia? Talk to us before you build agent work yourself.</h2><a class="go big inverse" href="/contact?topic=demo">Book a demo</a></div></section>
@endsection

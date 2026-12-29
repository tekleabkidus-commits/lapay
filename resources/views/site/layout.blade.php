@php($home = request()->path() === '/')
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $home ? config('lalapay.name').': '.lcfirst($title) : $title.' | '.config('lalapay.name') }}</title>
<meta name="description" content="{{ $about }}">
<meta property="og:title" content="{{ $title }}"><meta property="og:description" content="{{ $about }}"><meta property="og:type" content="website">
<link rel="icon" href="/icons/192.png">
@vite(['resources/app/app.css'])
</head>
<body class="site">
<a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:bg-card focus:p-3">Go to content</a>
<header class="wrap flex flex-wrap items-center gap-x-7 gap-y-1 py-4">
  <a href="/" class="text-xl font-bold tracking-tight me-auto">{{ config('lalapay.name') }}</a>
  <nav aria-label="Main" class="flex flex-wrap gap-x-6 max-md:order-3 max-md:w-full max-md:border-t max-md:border-line max-md:pt-1">
    @foreach (['/how-it-works' => 'How it works', '/operators' => 'Betting companies', '/agents' => 'Agents', '/developers' => 'Developers', '/security' => 'Security'] as $to => $label)
    <a href="{{ $to }}" class="min-h-11 inline-flex items-center hover:underline underline-offset-4 {{ '/'.request()->path() === $to ? 'font-semibold' : '' }}" @if ('/'.request()->path() === $to) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
  </nav>
  <a href="/contact" class="go">Contact</a>
</header>
<main id="main">@yield('main')</main>
<footer class="border-t border-line mt-24"><div class="wrap py-10 flex flex-wrap gap-x-10 gap-y-3 text-soft"><span class="font-semibold text-ink me-auto">{{ config('lalapay.name') }}</span>
  @if (config('lalapay.contact.email'))<a class="hover:underline" href="mailto:{{ config('lalapay.contact.email') }}">{{ config('lalapay.contact.email') }}</a>@endif
  @if (config('lalapay.contact.phone'))<a class="hover:underline" href="tel:{{ config('lalapay.contact.phone') }}">{{ config('lalapay.contact.phone') }}</a>@endif
  <a class="hover:underline" href="/developers">Developers</a><a class="hover:underline" href="/contact">Contact</a></div></footer>
</body>
</html>

<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>{{ $title }}</title>
<meta name="theme-color" content="#f6f6f3" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#131614" media="(prefers-color-scheme: dark)">
<link rel="icon" href="/icons/192.png">
@if ($manifest)
<link rel="manifest" href="{{ $manifest }}">
<link rel="apple-touch-icon" href="/icons/192.png">
@endif
@viteReactRefresh
@vite(['resources/app/app.css', "resources/app/$app/main.tsx"])
</head>
<body>
<div id="app"@if ($open) data-demo="open"@endif></div>
<noscript><p style="padding:24px">Please switch on JavaScript in your browser.</p></noscript>
</body>
</html>

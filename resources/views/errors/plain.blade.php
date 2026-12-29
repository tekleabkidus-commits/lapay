<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $title }}</title><link rel="icon" href="/icons/192.png">@vite(['resources/app/app.css'])</head>
<body><main class="min-h-dvh grid place-items-center p-6"><div class="text-center max-w-md"><h1 class="text-2xl font-semibold">{{ $title }}</h1><p class="text-soft mt-2">{{ $text ?? 'Please go back and try again.' }}</p><p class="mt-6"><a class="underline underline-offset-4" href="/">Go to the start page</a></p></div></main></body></html>

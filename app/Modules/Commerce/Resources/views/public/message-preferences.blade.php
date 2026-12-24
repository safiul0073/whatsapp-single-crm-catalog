<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Emails from :store', ['store' => $storeName]) }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="grid min-h-screen place-items-center bg-bg p-4">
    <main class="card w-full max-w-md space-y-4 p-6 text-center">
        @if($stopped)
            <h1 class="heading-4 font-bold text-title">{{ __('You are unsubscribed') }}</h1>
            <p class="text-sm text-body">{{ __(':store will not email you offers or follow-ups any more. You still get emails about orders you place.', ['store' => $storeName]) }}</p>
        @else
            <h1 class="heading-4 font-bold text-title">{{ __('Stop emails from :store?', ['store' => $storeName]) }}</h1>
            <p class="text-sm text-body">{{ __('You will not get offers or follow-ups by email. Emails about orders you place still arrive.') }}</p>
            <form method="POST" action="{{ $stopUrl }}">
                <button type="submit" class="btn btn-primary w-full justify-center">{{ __('Stop these emails') }}</button>
            </form>
        @endif
    </main>
</body>
</html>

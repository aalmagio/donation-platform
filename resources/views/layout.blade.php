@php
    $logo = config('branding.logo');
    $color = preg_match('/^#[0-9a-f]{6}$/i', (string) config('branding.color')) ? config('branding.color') : '#0b5f59';
@endphp
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') | {{ config('branding.name') }}</title>
    <link rel="stylesheet" href="{{ asset('css/donations.css') }}">
    <style @isset($nonce) nonce="{{ $nonce }}" @endisset>:root{--brand:{{ $color }}}</style>
    @stack('scripts')
</head>
<body>
<header class="site">
    @if ($logo)
        <img src="{{ str_starts_with($logo, 'https://') ? $logo : asset($logo) }}" alt="{{ config('branding.name') }}">
    @else
        <strong>{{ config('branding.name') }}</strong>
    @endif
</header>
<main>
    @yield('content')
</main>
<footer class="site">
    @if (config('branding.legal'))<p>{{ config('branding.legal') }}</p>@endif
    <p>
        @if (config('branding.privacy_url'))<a href="{{ config('branding.privacy_url') }}">Privacy</a>@endif
        @if (config('branding.email'))<a href="mailto:{{ config('branding.email') }}">{{ config('branding.email') }}</a>@endif
    </p>
</footer>
</body>
</html>

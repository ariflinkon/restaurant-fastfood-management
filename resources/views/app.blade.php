@php
    $base = rtrim(url('/'), '/');
    $en = in_array(request()->cookie('resto_lang'), ['en'], true);
    $icon = $brand['pictures']['favicon'] ?? $brand['pictures']['icon'] ?? $brand['pictures']['mark'];
@endphp
<!doctype html>
<html lang="{{ $en ? 'en' : 'bn' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title>{{ $en ? $brand['title_en'] : $brand['title'] }}</title>
    <meta name="description" content="রেস্টুরেন্ট, ফাস্টফুড, ক্যাফে ও বিরিয়ানি হাউসের অর্ডার, রান্নাঘর, বিল ও বাজারের হিসাব।">
    <meta name="theme-color" content="{{ $brand['colours']['main'] }}">
    <meta name="format-detection" content="telephone=no">
    <base href="{{ $base }}/">
    <link rel="icon" href="{{ $icon }}">
    <link rel="apple-touch-icon" href="{{ $brand['pictures']['app'] ?? $icon }}">
    <link rel="manifest" href="{{ $base }}/manifest.webmanifest">
    @foreach (collect($brand['letters']['faces'])->filter(fn ($f) => str_contains($f['url'], 'bengali') && in_array($f['weight'], ['400', '400 800'], true))->take(2) as $face)
        <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ $face['url'] }}">
    @endforeach
    <style>
        @foreach ($brand['letters']['faces'] as $face)
        @font-face { font-family: '{{ $face['family'] }}'; font-weight: {{ $face['weight'] }}; font-display: swap; src: url('{{ $face['url'] }}') format('woff2'); unicode-range: {{ $face['range'] }}; }
        @endforeach
        :root { --main: {{ $brand['colours']['main'] }}; --accent: {{ $brand['colours']['accent'] }}; --body: {!! $brand['letters']['stack'] !!}; --head: {!! $brand['letters']['heading_stack'] !!}; }
    </style>
    @foreach ($files['css'] ?? [] as $css)
        <link rel="stylesheet" href="{{ $base }}/build/{{ $css }}">
    @endforeach
    <script>window.__BRAND = {{ Js::from($brand) }}; window.__BASE = {{ Js::from($base) }};</script>
    <script type="module" src="{{ $base }}/build/{{ $files['file'] }}"></script>
</head>
<body><div id="root"></div><noscript>এই পাতা দেখতে JavaScript চালু করুন।</noscript></body>
</html>

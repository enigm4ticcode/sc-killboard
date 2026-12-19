<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#030b18">
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" type="image/svg+xml" href="/icon.svg">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    {{-- Space and the typeface come with the HTML, so nothing pops in or jumps. The conditions match app.css. --}}
    <link rel="preload" as="image" type="image/avif" href="{{ Vite::asset('resources/images/space-wide.avif') }}" media="(min-aspect-ratio: 4001/5000)" fetchpriority="low">
    <link rel="preload" as="image" type="image/avif" href="{{ Vite::asset('resources/images/space-tall.avif') }}" media="(max-aspect-ratio: 4/5)" fetchpriority="low">
    <link rel="preload" as="font" type="font/woff2" href="{{ Vite::asset('node_modules/@fontsource-variable/saira/files/saira-latin-wght-normal.woff2') }}" crossorigin>
    {{-- The page's own chunk is listed too, so its styles arrive with the HTML and nothing shifts. --}}
    @vite(['resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
    @inertiaHead
    @isset($structuredData)
        {{-- For search engines. It is data, not a script that runs, and the encoding leaves no "<", ">", "&" or quote in it, so no name can end the element. --}}
        <script type="application/ld+json">{!! Illuminate\Support\Js::encode($structuredData) !!}</script>
    @endisset
</head>
<body>
    {{-- Space and what moves in it (sky.css): six groups of up to 15 stars. It is outside the app, so it stays as it is while pages change. --}}
    <div class="sky" aria-hidden="true">@for ($group = 0; $group < 6; $group++)<b>@for ($star = 0; $star < 15; $star++)<i></i>@endfor</b>@endfor</div>
    @inertia
</body>
</html>

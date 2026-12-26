<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- potrebné pre POST cez fetch (asistent) — Inertia si inak vystačí s cookie --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- vzhľad skôr než sa čokoľvek vykreslí, aby stránka neblikla v opačnej farbe (useTone.ts) --}}
        <script>
            (function () {
                var tone = 'dark';
                try { if (localStorage.getItem('gros_tone') === 'light') tone = 'light'; } catch (e) {}
                document.documentElement.dataset.tone = tone;
                document.documentElement.classList.toggle('dark', tone === 'dark');
            })();
        </script>

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" />
        <link href="https://fonts.bunny.net/css?family=bricolage-grotesque:600,700,800" rel="stylesheet" />

        @routes
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>

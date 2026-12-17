<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>incident-mcp · Autonomous Triage</title>
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link
            href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700|jetbrains-mono:400,500,600,700&display=swap"
            rel="stylesheet"
        />
        @vite(['resources/css/app.css', 'resources/js/app.ts'])
    </head>
    <body class="bg-black text-zinc-100 font-sans antialiased selection:bg-emerald-500/30 selection:text-emerald-200">
        <div id="app"></div>
    </body>
</html>

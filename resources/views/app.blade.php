<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        <link rel="icon" href="/favicon.ico?v=2" sizes="any">
        <link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png?v=2">
        <meta name="theme-color" content="#f3f4f1" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#121311" media="(prefers-color-scheme: dark)">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        {{-- Plain HTML, not React: when the build is out of date, React is the old one too. --}}
        @if (auth()->user()?->isAdmin() && ($appVersion = app(\App\Support\AppVersion::class))->stale())
            @php($build = $appVersion->build())
            <div role="status" style="position: fixed; right: 16px; bottom: 16px; z-index: 9999; max-width: 420px; padding: 12px 14px; border-radius: 10px; border: 1px solid #f59e0b; background: #fffbeb; color: #78350f; font: 13px/1.45 ui-sans-serif, system-ui, sans-serif; box-shadow: 0 4px 16px rgb(0 0 0 / 0.12);">
                <strong style="display: block; margin-bottom: 2px;">These pages are older than the panel's code</strong>
                The code is at {{ $appVersion->toArray()['short'] }}, but the pages were built
                {{ $build !== null ? 'from '.$build['short'] : 'before builds recorded their commit' }}.
                New features stay hidden until you run
                <code style="font-family: ui-monospace, monospace; background: #fef3c7; padding: 0 3px; border-radius: 3px;">npm ci &amp;&amp; npm run build</code>
                on the server.
            </div>
        @endif
        <x-inertia::app />
    </body>
</html>

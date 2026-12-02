<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">

<link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v={{ filemtime(public_path('favicon.svg')) }}">
<meta name="theme-color" content="#f1f3f7">
{{-- PWA (DECISIONS.md §78): installable on a phone home screen; public/sw.js has no offline cache. --}}
<link rel="manifest" href="/manifest.webmanifest">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="SkillOS">
{{-- Chrome offers installing once per page load; keep the offer for the install banner. --}}
<script>
    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        window.skillosInstallPrompt = event;
        window.dispatchEvent(new Event('skillos-install-ready'));
    });
</script>

<title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name', 'SkillOS') }}</title>

{{-- Apply the saved theme before first paint. Light is the default (DECISIONS.md §70). --}}
<script>
    (function () {
        try {
            if (localStorage.getItem('theme') === 'dark') {
                document.documentElement.classList.add('dark');
                document.querySelector('meta[name=theme-color]').setAttribute('content', '#161b22');
            }
        } catch (e) {}
    })();
</script>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">

@vite(['resources/css/app.css', 'resources/js/app.js'])

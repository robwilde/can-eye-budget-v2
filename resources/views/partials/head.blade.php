<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

<link rel="icon" href="/favicon.ico?v=2" sizes="any">
<link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=2">

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
<script>
    try { window.localStorage.setItem('flux.appearance', 'light'); } catch (e) {}
    window.Flux.applyAppearance = () => document.documentElement.classList.remove('dark');
    window.Flux.applyAppearance();
</script>

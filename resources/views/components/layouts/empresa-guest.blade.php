<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ tenant('name') ?? 'Empresa' }} -- Panel</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="flex min-h-screen flex-col items-center justify-center bg-[#f2f7fa] px-6 py-12 font-sans text-ink antialiased">
    <a href="{{ route('web.home') }}" class="mb-6 flex items-center gap-2.5">
        <span class="grid h-10 w-10 place-items-center rounded-[10px] bg-web-blue text-base font-extrabold text-white">{{ mb_substr(tenant('name') ?? 'E', 0, 1) }}</span>
        <span class="text-lg font-extrabold text-ink">{{ tenant('name') }}</span>
    </a>
    <div class="w-full max-w-sm">
        {{ $slot }}
    </div>
    @livewireScripts
</body>
</html>

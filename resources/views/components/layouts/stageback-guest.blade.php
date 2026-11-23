<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>StageBACK</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="bg-app-bg font-sans text-ink antialiased">
    {{ $slot }}
    @livewireScripts
</body>
</html>

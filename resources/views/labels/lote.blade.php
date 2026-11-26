<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    @include('labels._estilos')
</head>
<body>
    {{-- StageCLI · carga masiva: las etiquetas de todas las guías de la carga en un solo PDF. --}}
    @foreach ($lote as ['guia' => $guia, 'etiquetas' => $etiquetas])
        @include('labels._etiquetas')
    @endforeach
</body>
</html>

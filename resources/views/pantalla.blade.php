<!DOCTYPE html>
<html lang="es" class="h-full">
<head>
    <meta charset="utf-8">
    {{-- Tableta fija en el mostrador: sin zoom con los dedos ni rebote al tocar. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title>Horarios · {{ $sucursal->razon_social }}</title>

    {{-- Sin sesión ni token: la API es pública y de solo lectura. --}}
    <meta name="pantalla-api" content="{{ url('/pantalla-api/horarios/' . $sucursal->slug) }}">
    <meta name="pantalla-sucursal" content="{{ $sucursal->razon_social }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&family=Jim+Nightshade&display=swap" rel="stylesheet">

    <link href="{{ mix('/css/pantalla.css') }}" rel="stylesheet">
</head>
<body class="h-full">
    <div id="pantalla" class="h-full"></div>
    <script src="{{ mix('/js/pantalla.js') }}" defer></script>
</body>
</html>

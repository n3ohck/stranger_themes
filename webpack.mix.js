const mix = require('laravel-mix');

/*
 |--------------------------------------------------------------------------
 | Mix Asset Management
 |--------------------------------------------------------------------------
 |
 | Dos aplicaciones independientes:
 |
 |   app.js     -> dashboard y reportes con Inertia, dentro del panel de Backpack.
 |   pos.js     -> punto de venta, SPA propia servida en /pos.
 |   tienda.js  -> tienda en línea pública, servida en /comprar.
 |   pantalla.js -> pantalla de horarios del mostrador, servida en /horarios/{slug}.
 |
 | Se compilan por separado a propósito: el POS no debe arrastrar element-plus
 | ni chart.js, y el panel no debe cargar el reset de Tailwind.
 |
 */
mix.js('resources/js/app.js', 'public/js')
    .postCss("resources/css/app.css", "public/css", [
        //
    ]);

mix.js('resources/js/pos/main.js', 'public/js/pos.js')
    .postCss('resources/css/pos.css', 'public/css', [
        require('tailwindcss'),
        require('autoprefixer'),
    ]);

mix.js('resources/js/tienda/main.js', 'public/js/tienda.js')
    .postCss('resources/css/tienda.css', 'public/css', [
        require('tailwindcss'),
        require('autoprefixer'),
    ]);

mix.js('resources/js/pantalla/main.js', 'public/js/pantalla.js')
    .postCss('resources/css/pantalla.css', 'public/css', [
        require('tailwindcss'),
        require('autoprefixer'),
    ]);

mix.vue();

// En producción cada archivo lleva su huella (tienda.js?id=…): mix() la agrega
// en las vistas y el navegador baja la versión nueva en cada despliegue en vez
// de seguir usando la que tenía en caché.
if (mix.inProduction()) {
    mix.version();
}

mix.webpackConfig({
    output: {
        chunkFilename: "js/[name].js?id=[chunkhash]",
    },
});

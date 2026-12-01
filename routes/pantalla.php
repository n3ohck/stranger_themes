<?php

use App\Http\Controllers\Pantalla\HorariosController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API de la pantalla de horarios del mostrador
|--------------------------------------------------------------------------
|
| Prefijo /pantalla-api. Público, de solo lectura y SIN el grupo `api` ni el
| grupo `web` (RouteServiceProvider):
|
| - Sin `api`: su throttle:api cuenta por IP sin prefijo y la tableta está en
|   la misma red que los cajeros; cada consulta de la pantalla le gastaría el
|   cupo al POS. Lleva su propio límite con nombre.
| - Sin `web`: sin sesión, el scope de sucursal no puede colarse aunque en ese
|   navegador alguien haya entrado al panel. La sucursal es la de la URL.
|
*/

Route::get('horarios/{sucursal:slug}', [HorariosController::class, 'show'])
    ->name('horarios');

<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function(){ return redirect('/admin'); });
Route::get('/home', function(){ return redirect('/admin'); });

/*
 * Punto de venta.
 *
 * Entrada separada del panel de administración: los cajeros llegan a /pos y no
 * pasan por Backpack. El blade solo monta el SPA; la autenticación ocurre
 * dentro, contra /pos-api, por JWT. El comodín deja que vue-router maneje sus
 * propias rutas sin que Laravel devuelva 404 al recargar una pantalla interna.
 */
Route::view('/pos/{cualquiera?}', 'pos')
    ->where('cualquiera', '.*')
    ->name('pos');

/*
 * Tienda en línea.
 *
 * Ruta pública pensada para enlazarse desde strangerthemes.com. El comodín deja que
 * vue-router maneje sus propias pantallas al recargar, igual que en el POS.
 */
// Regreso del cliente desde Stripe. Va antes del comodín, que si no se la traga,
// y es ruta web porque redirige a las pantallas de la tienda.
Route::get('/comprar/retorno', [\App\Http\Controllers\Tienda\CheckoutController::class, 'retorno'])
    ->middleware(['throttle:tienda-retorno', 'tienda.seguridad'])
    ->name('tienda.retorno');

Route::view('/comprar/{cualquiera?}', 'tienda')
    ->middleware('tienda.seguridad')
    ->where('cualquiera', '.*')
    ->name('tienda');

/*
 * Pantalla de horarios del mostrador.
 *
 * Una tableta frente a los clientes con los horarios disponibles de la sucursal,
 * que se identifica por su "Nombre en la URL" (sucursales.slug). Sin slug, 404.
 * Los datos salen de /pantalla-api, sin sesión (routes/pantalla.php).
 */
Route::get('/horarios/{sucursal:slug}', [\App\Http\Controllers\Pantalla\HorariosController::class, 'pagina'])
    ->middleware('tienda.seguridad')
    ->name('pantalla.pagina');

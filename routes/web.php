<?php

use App\Http\Controllers\DescargarCpeController;
use App\Http\Controllers\ImprimirComprobanteController;
use App\Http\Controllers\ImprimirCotizacionController;
use App\Http\Controllers\ImprimirGuiaController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::get('/comprobantes/{comprobante}/{tipo}', DescargarCpeController::class)
    ->whereIn('tipo', ['xml', 'cdr'])
    ->name('comprobantes.cpe');

Route::get('/cotizaciones/{cotizacion}/imprimir', ImprimirCotizacionController::class)
    ->name('cotizaciones.imprimir');

Route::get('/guias/{guia}/imprimir', ImprimirGuiaController::class)
    ->name('guias.imprimir');

Route::get('/comprobantes/{comprobante}/imprimir', ImprimirComprobanteController::class)
    ->name('comprobantes.imprimir');

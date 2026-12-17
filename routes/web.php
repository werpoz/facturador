<?php

use App\Http\Controllers\DescargarCpeController;
use App\Http\Controllers\ImprimirComprobanteController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::get('/comprobantes/{comprobante}/{tipo}', DescargarCpeController::class)
    ->whereIn('tipo', ['xml', 'cdr'])
    ->name('comprobantes.cpe');

Route::get('/comprobantes/{comprobante}/imprimir', ImprimirComprobanteController::class)
    ->name('comprobantes.imprimir');

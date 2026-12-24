<?php

use Illuminate\Support\Facades\Route;
use Splitter\AdminController;

// /api/admin/extensions/splitter: administrators only, the panel sees to it.
Route::get('/families', [AdminController::class, 'families']);
Route::get('/families/{family}/repair', [AdminController::class, 'plan'])->whereNumber('family');
Route::post('/families/{family}/repair', [AdminController::class, 'repair'])->whereNumber('family');
Route::get('/rules', [AdminController::class, 'rules']);
Route::put('/rules', [AdminController::class, 'save']);
Route::get('/servers', [AdminController::class, 'servers']);
Route::get('/of/{id}', [AdminController::class, 'of'])->where('id', '[0-9a-f-]+');

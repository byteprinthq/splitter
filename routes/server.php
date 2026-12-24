<?php

use Illuminate\Support\Facades\Route;
use Splitter\PartsController;

// /api/client/servers/{server}/extensions/splitter. The panel lets every person of a server through: each action checks its own right.
Route::get('/', [PartsController::class, 'index']);
Route::get('/states', [PartsController::class, 'states']);
Route::get('/choices', [PartsController::class, 'choices']);
Route::post('/parts', [PartsController::class, 'create']);
Route::put('/shares', [PartsController::class, 'change']);
Route::post('/parts/{part}/dissolve', [PartsController::class, 'dissolve'])->whereNumber('part');

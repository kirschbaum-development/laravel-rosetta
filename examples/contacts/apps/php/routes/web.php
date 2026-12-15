<?php

use App\Http\Controllers\DuplicatesController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DuplicatesController::class, 'index']);
Route::get('/duplicates/state', [DuplicatesController::class, 'state']);
Route::post('/duplicates', [DuplicatesController::class, 'store']);
Route::post('/duplicates/clear', [DuplicatesController::class, 'clear']);

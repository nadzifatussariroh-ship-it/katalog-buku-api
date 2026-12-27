<?php

use App\Http\Controllers\BookController;
use App\Http\Controllers\SyncController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/books/sync', [SyncController::class, 'syncBooks']);
Route::get('/sync-logs', [SyncController::class, 'logs']);
Route::apiResource('books', BookController::class);
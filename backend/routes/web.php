<?php

use App\Http\Controllers\Admin\AiImageController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Posters from the team's AI, behind the admin login (web session).
Route::get('/ai-images/{image}', [AiImageController::class, 'show'])
    ->whereNumber('image')->name('ai-images.show');

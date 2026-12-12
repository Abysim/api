<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Passport sends a signed-out OAuth authorization (the MCP connector) to route('login'); the Filament login brings the
// owner back to it afterwards.
Route::redirect('/login', '/admin/login')->name('login');

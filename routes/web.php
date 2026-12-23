<?php

use Goldnead\Tickets\Http\Controllers\DoorController;
use Goldnead\Tickets\Http\Controllers\MollieController;
use Goldnead\Tickets\Http\Controllers\OrderController;
use Goldnead\Tickets\Http\Controllers\SaleController;
use Illuminate\Support\Facades\Route;

/*
| The parameters are `{ticketSale}` and `{ticketOrder}`, plain strings that the
| controllers look up themselves. A binding on `{sale}` or `{order}` would claim
| that name for every other addon on the site.
*/
Route::prefix(trim((string) config('tickets.route_prefix', 'tickets'), '/'))->name('tickets.')->group(function () {
    $uuid = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    // All the names Laravel and a site may know it by; excluding a subclass does
    // not exclude its parent.
    $csrf = [
        'App\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    ];

    Route::get('sale/{ticketSale}', [SaleController::class, 'show'])->where('ticketSale', $uuid)->name('sale');
    Route::post('sale/{ticketSale}', [SaleController::class, 'order'])->where('ticketSale', $uuid)
        ->middleware('throttle:20,1')->name('sale.order');

    Route::get('order/{ticketOrder}', [OrderController::class, 'show'])->where('ticketOrder', $uuid)->name('order');

    /*
    | The door. The signature in the address is the key, not a login: helpers at
    | a concert have no account. That is also why there is no CSRF token to
    | expire while a phone waits for the doors to open: these requests carry no
    | cookie anybody could misuse.
    */
    Route::prefix('door/{ticketSale}/{version}')->where(['ticketSale' => $uuid, 'version' => '[0-9]+'])
        ->middleware('signed:relative')
        ->withoutMiddleware($csrf)
        ->group(function () {
            Route::get('/', [DoorController::class, 'show'])->name('door');
            Route::post('scan', [DoorController::class, 'scan'])->middleware('throttle:240,1')->name('door.scan');
            Route::post('search', [DoorController::class, 'search'])->middleware('throttle:120,1')->name('door.search');
            Route::post('admit', [DoorController::class, 'admit'])->middleware('throttle:240,1')->name('door.admit');
            Route::post('undo', [DoorController::class, 'undo'])->middleware('throttle:120,1')->name('door.undo');
        });

    // Registered at Mollie as the redirect URL, letter by letter.
    Route::get('mollie/callback', [MollieController::class, 'callback'])->name('mollie.callback');
    Route::post('mollie/webhook/{ticketSeller}', [MollieController::class, 'webhook'])->where('ticketSeller', $uuid)
        ->withoutMiddleware($csrf)->name('mollie.webhook');

    // A file of its own and not a script tag: a site with a content security
    // policy allows scripts from itself, but none inside the page.
    Route::get('door.js', [DoorController::class, 'script'])->name('door.script');
});

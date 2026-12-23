<?php

use Goldnead\Tickets\Http\Controllers\Cp\OrderActionController;
use Goldnead\Tickets\Http\Controllers\Cp\SaleController;
use Goldnead\Tickets\Http\Controllers\Cp\SellerController;
use Illuminate\Support\Facades\Route;

// Nothing is bound to `{ticketSale}` or `{ticketSeller}`. A binding would claim
// the name for every addon on the site.
Route::prefix('tickets')->name('tickets.')->group(function (): void {
    Route::middleware('can:view tickets')->group(function (): void {
        Route::get('/', [SaleController::class, 'index'])->name('index');
        Route::get('{ticketSale}', [SaleController::class, 'show'])->whereNumber('ticketSale')->name('show');
        Route::get('{ticketSale}/guests.csv', [SaleController::class, 'guests'])->whereNumber('ticketSale')->name('guests');
    });

    Route::middleware('can:manage tickets')->group(function (): void {
        Route::get('create', [SaleController::class, 'create'])->name('create');
        Route::post('/', [SaleController::class, 'store'])->name('store');
        Route::get('{ticketSale}/edit', [SaleController::class, 'edit'])->whereNumber('ticketSale')->name('edit');
        Route::patch('{ticketSale}', [SaleController::class, 'update'])->whereNumber('ticketSale')->name('update');
        Route::delete('{ticketSale}', [SaleController::class, 'destroy'])->whereNumber('ticketSale')->name('destroy');
        Route::post('{ticketSale}/door', [SaleController::class, 'renewDoor'])->whereNumber('ticketSale')->name('door');

        Route::prefix('sellers')->name('sellers.')->group(function (): void {
            Route::get('/', [SellerController::class, 'index'])->name('index');
            Route::get('create', [SellerController::class, 'create'])->name('create');
            Route::post('/', [SellerController::class, 'store'])->name('store');
            Route::get('{ticketSeller}/edit', [SellerController::class, 'edit'])->whereNumber('ticketSeller')->name('edit');
            Route::patch('{ticketSeller}', [SellerController::class, 'update'])->whereNumber('ticketSeller')->name('update');
            Route::delete('{ticketSeller}', [SellerController::class, 'destroy'])->whereNumber('ticketSeller')->name('destroy');
            Route::post('{ticketSeller}/mollie', [SellerController::class, 'connect'])->whereNumber('ticketSeller')->name('connect');
            Route::delete('{ticketSeller}/mollie', [SellerController::class, 'disconnect'])->whereNumber('ticketSeller')->name('disconnect');
        });
    });

    Route::post('{ticketSale}/refund', [SaleController::class, 'refundAll'])->whereNumber('ticketSale')
        ->middleware('can:refund tickets')->name('refund');

    // Every action asks for its own permission on top.
    Route::prefix('orders')->name('orders.')->middleware('can:view tickets')->group(function (): void {
        Route::post('actions', [OrderActionController::class, 'run'])->name('actions.run');
        Route::post('actions/list', [OrderActionController::class, 'bulkActions'])->name('actions.bulk');
    });
});

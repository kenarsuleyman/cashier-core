<?php

use CashierCore\Http\Controllers\CallbackController;
use CashierCore\Http\Controllers\InvoicePaymentController;
use CashierCore\Http\Controllers\WebhookController;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

// Cashier routes are not in the "web" group: gateways POST cross-site (no session / CSRF).

// Gateways POST (or redirect) the customer back here after 3DS / hosted pages.
Route::match(['get', 'post'], 'callback/{gateway}/{payment}', CallbackController::class)->name('callback');

Route::post('webhook/{gateway}', WebhookController::class)->name('webhook');

// Signed pay pages for customers.
Route::middleware(['signed', SubstituteBindings::class])->group(function () {
    Route::get('invoices/{invoice}/pay', [InvoicePaymentController::class, 'invoice'])->name('invoices.pay');
    Route::get('payments/{payment}', [InvoicePaymentController::class, 'payment'])->name('payments.show');
});

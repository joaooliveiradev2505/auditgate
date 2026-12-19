<?php

use App\Http\Controllers\Api\AuditWebhookController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\Internal\ToolController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Middleware\VerifyInternalToken;
use App\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::prefix('internal')
    ->middleware(VerifyInternalToken::class)
    ->group(function () {
        Route::get('/purchase-orders/{poNumber}', [ToolController::class, 'showPurchaseOrder']);
        Route::get('/invoices/check-duplicate', [ToolController::class, 'checkDuplicateInvoice']);
        Route::get('/vendors/{taxId}/history', [ToolController::class, 'vendorPriceHistory']);
    });

// Operator UI & FinOps Observability (Phase 5)
Route::get('/dashboard/metrics', [DashboardController::class, 'metrics']);
Route::get('/purchase-orders', [DashboardController::class, 'purchaseOrders']);
Route::get('/purchase-orders/{purchaseOrder}', [DashboardController::class, 'showPurchaseOrder']);
Route::get('/vendors', [DashboardController::class, 'vendors']);

Route::get('/invoices', [InvoiceController::class, 'index']);
Route::post('/invoices', [InvoiceController::class, 'store']);
Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
Route::get('/invoices/{invoice}/file', [InvoiceController::class, 'file']);
Route::post('/invoices/{invoice}/review', [InvoiceController::class, 'review']);

Route::post('/webhooks/audit-completed', [AuditWebhookController::class, 'handle'])
    ->middleware(VerifyWebhookSignature::class);

<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('whatsapp-widget')->group(function () {
    Route::get('/config', [\App\Http\Controllers\Api\WhatsAppWidgetController::class, 'config']);
    Route::post('/click', [\App\Http\Controllers\Api\WhatsAppWidgetController::class, 'trackClick'])->middleware('throttle:10,1');
});

// VTU Webhooks (No auth, direct callback from providers)
Route::post('/vtu/webhook/datasub247', [\App\Http\Controllers\Service\VtuPurchaseController::class, 'webhookDatasub']);

// NINAuth verification events. Stored raw and never trusted as a
// result; the verification-report is fetched for reconciliation.
Route::post('/webhooks/ninauth', [\App\Http\Controllers\Api\NinAuthWebhookController::class, 'handle'])
    ->middleware('throttle:60,1');

Route::prefix('v1')->group(function () {
    Route::post('/auth/apply-api', [\App\Http\Controllers\Api\AuthController::class, 'applyForApi'])->middleware(['auth', 'throttle:5,1']);

    Route::prefix('logistics')->group(function () {
        Route::post('/auth/login', [\App\Http\Controllers\Api\Logistics\LogisticsApiController::class, 'authenticate'])
            ->middleware('throttle:5,1');
        Route::post('/auth/register', [\App\Http\Controllers\Api\Logistics\LogisticsApiController::class, 'register'])
            ->middleware('throttle:5,1');
        Route::post('/auth/validate', [\App\Http\Controllers\Api\Logistics\LogisticsApiController::class, 'validateToken']);
        Route::post('/auth/revoke', [\App\Http\Controllers\Api\Logistics\LogisticsApiController::class, 'revokeToken']);

        Route::prefix('ops')->middleware('feature:logistics_ops')->group(function () {
            Route::post('/auth/login', [\App\Http\Controllers\Api\LogisticsOps\StaffAuthApiController::class, 'login'])->middleware('throttle:5,1');
            Route::post('/auth/logout', [\App\Http\Controllers\Api\LogisticsOps\StaffAuthApiController::class, 'logout'])->middleware(['logistics.jwt', 'throttle:20,1']);

            Route::middleware(['logistics.jwt', 'throttle:60,1'])->group(function () {
                Route::get('/orders', [\App\Http\Controllers\Api\LogisticsOps\OrdersApiController::class, 'index'])
                    ->middleware('logistics.permission.api:logistics.shipments.monitor');
                Route::post('/orders/{order}/status', [\App\Http\Controllers\Api\LogisticsOps\OrdersApiController::class, 'updateStatus'])
                    ->middleware('logistics.permission.api:logistics.orders.update_status');
            });
        });
    });

    // Chatbot API Endpoints
    Route::prefix('chatbot')->middleware('throttle:60,1')->group(function () {
        Route::post('/chat', [\App\Http\Controllers\Api\ChatbotController::class, 'chat']);
        Route::post('/feedback', [\App\Http\Controllers\Api\ChatbotController::class, 'feedback']);
        Route::post('/handoff', [\App\Http\Controllers\Api\ChatbotController::class, 'handoff']);
    });

    // WhatsApp Widget Endpoints
    Route::prefix('whatsapp-widget')->group(function () {
        Route::get('/config', [\App\Http\Controllers\Api\WhatsAppWidgetController::class, 'config']);
        Route::post('/click', [\App\Http\Controllers\Api\WhatsAppWidgetController::class, 'trackClick'])->middleware('throttle:10,1');
    });

    Route::middleware(['api.envelope', 'api.token', 'api.consent', 'api.testmode', 'api.endpoint', 'api.ratelimit'])->group(function () {
        Route::get('/me', [\App\Http\Controllers\Api\AuthController::class, 'me']);
        Route::delete('/auth/token', [\App\Http\Controllers\Api\AuthController::class, 'revokeCurrent']);

        Route::post('/verifications/nin', [\App\Http\Controllers\Api\VerificationController::class, 'verifyNin'])->middleware('kyc.enforce');
        Route::post('/verifications/bvn', [\App\Http\Controllers\Api\VerificationController::class, 'verifyBvn'])->middleware('kyc.enforce');
        Route::post('/verifications/clearance', [\App\Http\Controllers\Api\VerificationController::class, 'verifyClearance'])->middleware('kyc.enforce');
        Route::post('/verifications/ipe', [\App\Http\Controllers\Api\VerificationController::class, 'verifyClearance'])->middleware('kyc.enforce');
        Route::post('/verifications/validation', [\App\Http\Controllers\Api\VerificationController::class, 'verifyValidation'])->middleware('kyc.enforce');
        Route::post('/verifications/cac', [\App\Http\Controllers\Api\IdentityApiController::class, 'cac'])->middleware('kyc.enforce');
        Route::post('/verifications/tin', [\App\Http\Controllers\Api\IdentityApiController::class, 'tin'])->middleware('kyc.enforce');
        Route::post('/verifications/drivers-licence', [\App\Http\Controllers\Api\IdentityApiController::class, 'driversLicence'])->middleware('kyc.enforce');
        Route::post('/verifications/voters-card', [\App\Http\Controllers\Api\IdentityApiController::class, 'votersCard'])->middleware('kyc.enforce');
        Route::post('/verifications/phone', [\App\Http\Controllers\Api\IdentityApiController::class, 'phone'])->middleware('kyc.enforce');
        Route::post('/verifications/share-code', [\App\Http\Controllers\Api\IdentityApiController::class, 'shareCode'])->middleware('kyc.enforce');
        Route::post('/verifications/selfie', [\App\Http\Controllers\Api\IdentityApiController::class, 'selfie'])->middleware('kyc.enforce');
        Route::get('/verifications', [\App\Http\Controllers\Api\ReconciliationController::class, 'verifications']);
        Route::get('/charges', [\App\Http\Controllers\Api\ReconciliationController::class, 'charges']);
        Route::get('/request-logs', [\App\Http\Controllers\Api\ReconciliationController::class, 'requestLogs']);
        Route::get('/verifications/{id}', [\App\Http\Controllers\Api\VerificationController::class, 'getResult']);
        Route::delete('/verifications/{id}', [\App\Http\Controllers\Api\VerificationController::class, 'eraseResult']);
        Route::get('/verifications/nin/slip/{id}/{type}', [\App\Http\Controllers\Service\PdfReportController::class, 'ninSlip']);
        Route::get('/verifications/report/{id}', [\App\Http\Controllers\Service\PdfReportController::class, 'verificationReport']);


        Route::get('/webhooks', [\App\Http\Controllers\Api\DeveloperWebhookController::class, 'index']);
        Route::post('/webhooks', [\App\Http\Controllers\Api\DeveloperWebhookController::class, 'store']);
        Route::post('/webhooks/test', [\App\Http\Controllers\Api\DeveloperWebhookController::class, 'test']);
        Route::delete('/webhooks/{id}', [\App\Http\Controllers\Api\DeveloperWebhookController::class, 'destroy'])->whereNumber('id');

        Route::get('/legal/catalog', [\App\Http\Controllers\Api\LegalCatalogController::class, 'index']);
        Route::get('/legal/catalog/{documentType}', [\App\Http\Controllers\Api\LegalCatalogController::class, 'show']);
        Route::get('/legal/pricing/{documentType}', [\App\Http\Controllers\Api\LegalCatalogController::class, 'pricing']);

        Route::prefix('vtu')->middleware(['feature:vtu_services', 'kyc.enforce'])->group(function () {
            Route::post('/electricity/validate', [\App\Http\Controllers\Api\VtuApiController::class, 'validateElectricity']);
            Route::post('/cable/validate', [\App\Http\Controllers\Api\VtuApiController::class, 'validateCable']);
            Route::get('/catalog/{serviceType}', [\App\Http\Controllers\Service\VtuPurchaseController::class, 'catalog']);
            Route::post('/airtime', [\App\Http\Controllers\Api\VtuApiController::class, 'airtime']);
            Route::post('/data', [\App\Http\Controllers\Api\VtuApiController::class, 'data']);
            Route::post('/cable', [\App\Http\Controllers\Api\VtuApiController::class, 'cable']);
            Route::post('/electricity', [\App\Http\Controllers\Api\VtuApiController::class, 'electricity']);
        });
    });
});

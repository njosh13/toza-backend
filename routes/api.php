<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\CalculationController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EngagementLetterController;
use App\Http\Controllers\Api\V1\EstimateController;
use App\Http\Controllers\Api\V1\FirmController;
use App\Http\Controllers\Api\V1\MatterController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\TaxationController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| /api/v1: the contract (docs: api contract, revision 3)
|--------------------------------------------------------------------------
| Cookie-session SPA auth. bootstrap/app.php gives this group the session and
| CSRF middleware; the SPA first calls GET /sanctum/csrf-cookie.
*/

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');

// The logo is public and immutable (its file name is a content hash), so the
// letterhead canvas can load it cross-origin.
Route::get('/logos/{firm}/{file}', [FirmController::class, 'logoFile']);

Route::middleware(['auth:web', 'active'])->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::patch('/auth/me', [AuthController::class, 'update']);

        Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::get('/notification-preferences', [NotificationController::class, 'preferences']);
    Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences']);

    Route::get('/audit-logs', [AuditLogController::class, 'index']);

    Route::get('/documents', [DocumentController::class, 'index']);
    Route::post('/documents', [DocumentController::class, 'store']);

    Route::prefix('dashboard')->group(function (): void {
        Route::get('/summary', [DashboardController::class, 'summary']);
        Route::get('/ageing', [DashboardController::class, 'ageing']);
        Route::get('/monthly-billing', [DashboardController::class, 'monthlyBilling']);
        Route::get('/attention', [DashboardController::class, 'attention']);
        Route::get('/compliance', [DashboardController::class, 'compliance']);
        Route::get('/left-on-table', [DashboardController::class, 'leftOnTable']);
        Route::get('/performance', [DashboardController::class, 'performance']);
    });

    Route::prefix('reports')->group(function (): void {
        Route::get('/aged-debtors', [ReportController::class, 'agedDebtors']);
        Route::get('/unbilled-work', [ReportController::class, 'unbilledWork']);
        Route::get('/fees-by-schedule', [ReportController::class, 'feesBySchedule']);
        Route::get('/taxation-outcomes', [ReportController::class, 'taxationOutcomes']);
        Route::get('/compliance-exceptions', [ReportController::class, 'complianceExceptions']);
        Route::get('/productivity', [ReportController::class, 'productivity']);
    });

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::match(['put', 'patch'], '/users/{user}', [UserController::class, 'update']);

    Route::get('/clients', [ClientController::class, 'index']);
    Route::post('/clients', [ClientController::class, 'store']);
    Route::get('/clients/{client}', [ClientController::class, 'show']);
    Route::get('/clients/{client}/statement', [ClientController::class, 'statement']);
    Route::match(['put', 'patch'], '/clients/{client}', [ClientController::class, 'update']);
    Route::delete('/clients/{client}', [ClientController::class, 'destroy']);

    Route::get('/matters', [MatterController::class, 'index']);
    Route::post('/matters', [MatterController::class, 'store']);
    Route::get('/matters/{matter}', [MatterController::class, 'show']);
    Route::match(['put', 'patch'], '/matters/{matter}', [MatterController::class, 'update']);
    Route::delete('/matters/{matter}', [MatterController::class, 'destroy']);
    Route::get('/matters/{matter}/billing-summary', [MatterController::class, 'billingSummary']);

    Route::get('/firm', [FirmController::class, 'show']);
    Route::match(['put', 'patch'], '/firm', [FirmController::class, 'update']);
    Route::post('/firm/logo', [FirmController::class, 'uploadLogo']);
    Route::delete('/firm/logo', [FirmController::class, 'destroyLogo']);

    Route::get('/order/versions', [OrderController::class, 'versions']);
    Route::get('/order/matter-types', [OrderController::class, 'matterTypes']);
    Route::get('/order/rules', [OrderController::class, 'rules']);
    Route::get('/order/addons', [OrderController::class, 'addOns']);

    Route::post('/estimates/calculate', [CalculationController::class, 'estimate'])->middleware('throttle:calculate');
    Route::post('/bills/calculate', [CalculationController::class, 'bill'])->middleware('throttle:calculate');

    // `/estimates/calculate` is registered above, so the {estimate} routes cannot swallow it.
    Route::get('/estimates', [EstimateController::class, 'index']);
    Route::post('/estimates', [EstimateController::class, 'store']);
    Route::get('/estimates/{estimate}', [EstimateController::class, 'show']);
    Route::match(['put', 'patch'], '/estimates/{estimate}', [EstimateController::class, 'update']);
    Route::delete('/estimates/{estimate}', [EstimateController::class, 'destroy']);
    Route::post('/estimates/{estimate}/send', [EstimateController::class, 'send']);
    Route::post('/estimates/{estimate}/accept', [EstimateController::class, 'accept']);
    Route::post('/estimates/{estimate}/decline', [EstimateController::class, 'decline']);
    Route::post('/estimates/{estimate}/revise', [EstimateController::class, 'revise']);
    Route::post('/estimates/{estimate}/convert', [EstimateController::class, 'convert']);

    Route::get('/matters/{matter}/engagement-letters', [EngagementLetterController::class, 'index']);
    Route::post('/matters/{matter}/engagement-letters', [EngagementLetterController::class, 'store']);
    Route::match(['put', 'patch'], '/engagement-letters/{letter}', [EngagementLetterController::class, 'update']);
    Route::delete('/engagement-letters/{letter}', [EngagementLetterController::class, 'destroy']);
    Route::post('/engagement-letters/{letter}/issue', [EngagementLetterController::class, 'issue']);
    Route::post('/engagement-letters/{letter}/sign', [EngagementLetterController::class, 'sign']);

    // `/bills/calculate` is registered above, so the {bill} routes cannot swallow it.
    Route::get('/bills', [BillController::class, 'index']);
    Route::post('/bills', [BillController::class, 'store']);
    Route::get('/bills/{bill}', [BillController::class, 'show']);
    Route::match(['put', 'patch'], '/bills/{bill}', [BillController::class, 'update']);
    Route::delete('/bills/{bill}', [BillController::class, 'destroy']);
    Route::post('/bills/{bill}/review', [BillController::class, 'review']);
    Route::post('/bills/{bill}/return-to-draft', [BillController::class, 'returnToDraft']);
    Route::post('/bills/{bill}/issue', [BillController::class, 'issue']);
    Route::post('/bills/{bill}/agree', [BillController::class, 'agree']);
    Route::post('/bills/{bill}/dispute', [BillController::class, 'dispute']);
    Route::post('/bills/{bill}/revise', [BillController::class, 'revise']);
    Route::get('/bills/{bill}/events', [AuditLogController::class, 'billEvents']);
    Route::get('/bills/{bill}/interest', [BillController::class, 'interest']);
    Route::post('/bills/{bill}/interest-claim', [BillController::class, 'claimInterest']);
    Route::post('/bills/{bill}/payments', [PaymentController::class, 'store']);
    Route::post('/bills/{bill}/write-offs', [PaymentController::class, 'writeOff']);

    Route::post('/bills/{bill}/taxation', [TaxationController::class, 'store']);

    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments/{payment}/void', [PaymentController::class, 'void']);

    
    Route::get('/taxations', [TaxationController::class, 'index']);
    Route::get('/taxations/{taxation}', [TaxationController::class, 'show']);
    Route::match(['put', 'patch'], '/taxations/{taxation}', [TaxationController::class, 'update']);
    Route::patch('/taxations/{taxation}/items/{item}', [TaxationController::class, 'updateItem']);
    Route::post('/taxations/{taxation}/decision', [TaxationController::class, 'decide']);
    Route::post('/taxations/{taxation}/reasons-received', [TaxationController::class, 'reasonsReceived']);
    Route::post('/taxations/{taxation}/vouchers', [TaxationController::class, 'addVoucher']);
    Route::post('/taxations/{taxation}/certificates', [TaxationController::class, 'addCertificate']);
    Route::patch('/objections/{objection}', [TaxationController::class, 'updateObjection']);
    Route::delete('/vouchers/{voucher}', [TaxationController::class, 'destroyVoucher']);
    Route::get('/vouchers/{voucher}/file', [TaxationController::class, 'voucherFile'])->name('vouchers.file')->middleware('signed:relative');
    Route::delete('/certificates/{certificate}', [TaxationController::class, 'destroyCertificate']);
});
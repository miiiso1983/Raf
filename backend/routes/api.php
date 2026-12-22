<?php

use App\Modules\Academy\Http\Controllers\AcademyController;
use App\Modules\Enterprise\Http\Controllers\ApprovalController;
use App\Modules\Enterprise\Http\Controllers\BudgetController;
use App\Modules\Enterprise\Http\Controllers\CampaignController;
use App\Modules\Enterprise\Http\Controllers\CatalogController;
use App\Modules\Enterprise\Http\Controllers\ImportController;
use App\Modules\Enterprise\Http\Controllers\ReportController;
use App\Modules\Enterprise\Http\Controllers\ShelfReportController;
use App\Modules\Enterprise\Http\Middleware\ApiKeyAuth;
use App\Modules\FieldOps\Http\Controllers\EvidenceFileController;
use App\Modules\FieldOps\Http\Controllers\RequesterWorkController;
use App\Modules\FieldOps\Http\Controllers\SopController;
use App\Modules\FieldOps\Http\Controllers\WorkerWorkController;
use App\Modules\Finance\Http\Controllers\AdminFinanceController;
use App\Modules\Finance\Http\Controllers\FinanceDocumentController;
use App\Modules\Finance\Http\Controllers\RequesterFinanceController;
use App\Modules\Finance\Http\Controllers\WorkerFinanceController;
use App\Modules\Growth\Http\Controllers\GrowthController;
use App\Modules\Identity\Http\Controllers\AdminDirectoryController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\Identity\Http\Controllers\PasswordAuthController;
use App\Modules\Marketplace\Http\Controllers\PlanningController;
use App\Modules\Marketplace\Http\Controllers\TaskController;
use App\Modules\Marketplace\Http\Controllers\WorkerMarketController;
use App\Modules\Messaging\Http\Controllers\MessagingController;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\RetailNetwork\Http\Controllers\AdminRetailController;
use App\Modules\RetailNetwork\Http\Controllers\RetailLocationController;
use App\Modules\Settings\Http\Controllers\AdminSettingsController;
use App\Modules\Shared\Support\Geo;
use App\Modules\Tenancy\Http\Controllers\BranchController;
use App\Modules\Tenancy\Http\Controllers\MemberController;
use App\Modules\Tenancy\Http\Controllers\OrganizationController;
use App\Modules\Trust\Http\Controllers\AdminTrustController;
use App\Modules\Trust\Http\Controllers\TrustController;
use App\Modules\Verification\Http\Controllers\AdminVerificationController;
use App\Modules\Verification\Http\Controllers\EmailApprovalController;
use App\Modules\Workers\Http\Controllers\WorkerProfileController;
use Illuminate\Support\Facades\Route;

/*
 | RafGo API v1 — contract: packages/api-contract/openapi.yaml, conventions: docs/API_SPECIFICATION.md.
 | Every authenticated route resolves the active context server-side (ctx middleware).
 */
Route::prefix('v1')->group(function () {
    Route::get('/meta/governorates', fn () => response()->json(['data' => DB::table('governorates')->orderBy('id')->get()->map(fn ($g) => ['code' => $g->code, 'name' => json_decode($g->name, true),
        'capital' => isset(Geo::CAPITALS[$g->code]) ? array_combine(['lat', 'lng'], Geo::CAPITALS[$g->code]) : null])]));
    Route::get('/meta/service-types', fn () => response()->json(['data' => DB::table('service_types')->orderBy('id')->get()->map(fn ($s) => ['key' => $s->key, 'name' => json_decode($s->name, true)])]));
    Route::get('/meta/skills', fn () => response()->json(['data' => DB::table('skills')->orderBy('id')->get()->map(fn ($s) => ['key' => $s->key, 'name' => json_decode($s->name, true)])]));
    // Private evidence photo behind a short-lived signature (REQ-EVD-010); no bearer token needed, the signature is the grant.
    Route::get('/evidence/{evidence}/file', EvidenceFileController::class)->middleware('signed')->name('evidence.file');
    // Finance documents behind short-lived signatures (REQ-BIL-004): printable invoice (browser → PDF) and statement CSV.
    Route::get('/documents/invoices/{invoice}', [FinanceDocumentController::class, 'invoice'])->middleware('signed')->name('invoice.print');
    Route::get('/documents/statements/{organization}', [FinanceDocumentController::class, 'statementCsv'])->middleware('signed')->name('finance.statement.csv');

    // Report exports (REQ-RPT-001) behind short-lived signatures: CSV for Excel and a printable page for PDF.
    Route::get('/documents/shelf-reports/{org}', [ShelfReportController::class, 'export'])->middleware('signed')->name('reports.shelf.export');
    Route::get('/documents/reports/{scope}', [ReportController::class, 'export'])->middleware('signed')->name('reports.export');
    // Public read API for organization integrations (REQ-PRD-002), authenticated by organization API keys.
    Route::get('/public/products', [CatalogController::class, 'publicProducts'])->middleware([ApiKeyAuth::class.':catalog.read', 'throttle:60,1']);

    // Phase 6 private files behind short signatures, and the public certificate check (REQ-ACD-001).
    Route::get('/files/disputes/{event}', [TrustController::class, 'file'])->middleware('signed')->name('disputes.file');
    Route::get('/files/messages/{message}', [MessagingController::class, 'file'])->middleware('signed')->name('messages.file');
    Route::get('/files/portfolio/{item}', [AcademyController::class, 'portfolioPhoto'])->middleware('signed')->name('portfolio.photo');
    // ADR-066: one-tap company approval from the verification e-mail; the signature is the grant.
    Route::get('/email-actions/verification/{case}', [EmailApprovalController::class, 'show'])->middleware(['signed', 'throttle:30,1'])->name('verification.email');
    Route::post('/email-actions/verification/{case}', [EmailApprovalController::class, 'approve'])->middleware(['signed', 'throttle:10,1']);
    Route::get('/public/certificates/{code}', [AcademyController::class, 'verify'])->middleware('throttle:30,1');

    Route::middleware('throttle:otp')->group(function () {
        Route::post('/auth/otp/request', [AuthController::class, 'requestOtp']);
        Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp']);
    });
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/auth/register', [PasswordAuthController::class, 'register']);
        Route::post('/auth/register/resend', [PasswordAuthController::class, 'resend']);
        Route::post('/auth/register/verify', [PasswordAuthController::class, 'verify']);
        Route::post('/auth/login', [PasswordAuthController::class, 'login']);
        Route::post('/auth/password/forgot', [PasswordAuthController::class, 'forgot']);
        Route::post('/auth/password/reset', [PasswordAuthController::class, 'reset']);
    });

    Route::middleware(['auth:sanctum', 'ctx'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/mfa/setup', [MfaController::class, 'setup']);
        Route::post('/auth/mfa/confirm', [MfaController::class, 'confirm']);
        Route::post('/auth/mfa/verify', [MfaController::class, 'verify'])->middleware('throttle:otp');

        Route::get('/me', [MeController::class, 'show']);
        Route::patch('/me', [MeController::class, 'update']);
        Route::put('/me/push-token', [MeController::class, 'pushToken']);
        Route::post('/me/credentials', [PasswordAuthController::class, 'setCredentials'])->middleware('throttle:auth');
        Route::post('/me/credentials/verify', [PasswordAuthController::class, 'verifyCredentials'])->middleware('throttle:auth');
        Route::get('/me/devices', [MeController::class, 'devices']);
        Route::delete('/me/devices/{device}', [MeController::class, 'revokeDevice']);
        Route::post('/me/deletion-request', [MeController::class, 'requestDeletion']);
        Route::get('/me/invitations', [MemberController::class, 'myInvitations']);
        Route::post('/invitations/{invitation}/accept', [MemberController::class, 'acceptInvitation']);

        Route::get('/me/worker-profile', [WorkerProfileController::class, 'show']);
        Route::put('/me/worker-profile', [WorkerProfileController::class, 'upsert']);
        Route::post('/me/verification/documents', [WorkerProfileController::class, 'uploadDocument'])->middleware('throttle:uploads');
        Route::post('/me/verification/submit', [WorkerProfileController::class, 'submitVerification']);
        Route::get('/me/verification', [WorkerProfileController::class, 'verificationStatus']);

        Route::post('/organizations', [OrganizationController::class, 'store']);
        Route::prefix('/organizations/{organization}')->group(function () {
            Route::get('/', [OrganizationController::class, 'show']);
            Route::patch('/', [OrganizationController::class, 'update']);
            Route::post('/verification/submit', [OrganizationController::class, 'submitVerification']);
            Route::get('/branches', [BranchController::class, 'index']);
            Route::post('/branches', [BranchController::class, 'store']);
            Route::patch('/branches/{branch}', [BranchController::class, 'update']);
            Route::get('/members', [MemberController::class, 'index']);
            Route::post('/invitations', [MemberController::class, 'invite']);
            Route::put('/members/{member}/grants', [MemberController::class, 'updateGrants']);
            Route::delete('/members/{member}', [MemberController::class, 'remove']);

            // Task engine — requester side (Phase 2)
            Route::get('/tasks', [TaskController::class, 'index']);
            Route::post('/tasks', [TaskController::class, 'store'])->middleware('idempotent');
            Route::get('/tasks/{task}', [TaskController::class, 'show']);
            Route::patch('/tasks/{task}', [TaskController::class, 'update']);
            Route::post('/tasks/{task}/publish', [TaskController::class, 'publish']);
            Route::post('/tasks/{task}/cancel', [TaskController::class, 'cancel']);
            Route::post('/tasks/{task}/duplicate', [TaskController::class, 'duplicate'])->middleware('idempotent');
            Route::get('/tasks/{task}/applications', [TaskController::class, 'applications']);
            Route::post('/tasks/{task}/applications/{application}/select', [TaskController::class, 'select'])->middleware('idempotent');
            Route::post('/tasks/{task}/applications/{application}/reject', [TaskController::class, 'rejectApplication']);
            Route::post('/tasks/{task}/offers', [TaskController::class, 'offer'])->middleware('idempotent');
            Route::post('/tasks/{task}/offers/{offer}/revoke', [TaskController::class, 'revokeOffer']);
            Route::get('/calendar', [TaskController::class, 'calendar']);

            // Field operations — requester side (Phase 3)
            Route::get('/today', [RequesterWorkController::class, 'today']);
            Route::get('/work/review-queue', [RequesterWorkController::class, 'reviewQueue']);
            Route::get('/tasks/{task}/check-in-qr', [RequesterWorkController::class, 'qr']);
            Route::get('/tasks/{task}/assignments/{assignment}', [RequesterWorkController::class, 'show']);
            Route::post('/tasks/{task}/assignments/{assignment}/site-approval', [RequesterWorkController::class, 'siteApprove']);
            Route::post('/tasks/{task}/assignments/{assignment}/supervisor-check-in', [RequesterWorkController::class, 'supervisorCheckIn']);
            Route::post('/tasks/{task}/assignments/{assignment}/approve', [RequesterWorkController::class, 'approve']);
            Route::post('/tasks/{task}/assignments/{assignment}/request-correction', [RequesterWorkController::class, 'requestCorrection']);
            Route::post('/tasks/{task}/assignments/{assignment}/reject', [RequesterWorkController::class, 'reject']);
            Route::post('/tasks/{task}/assignments/{assignment}/no-show', [RequesterWorkController::class, 'resolveNoShow']);
            Route::post('/tasks/{task}/assignments/{assignment}/extensions', [RequesterWorkController::class, 'proposeExtension']);
            Route::post('/tasks/{task}/assignments/{assignment}/extensions/{extension}/decision', [RequesterWorkController::class, 'decideExtension']);
            Route::get('/sop-templates', [SopController::class, 'index']);
            Route::post('/sop-templates', [SopController::class, 'store']);
            Route::get('/sop-templates/{template}', [SopController::class, 'show']);
            Route::put('/sop-templates/{template}/draft', [SopController::class, 'saveDraft']);
            Route::post('/sop-templates/{template}/publish', [SopController::class, 'publish']);
            Route::post('/campaigns', [PlanningController::class, 'storeCampaign'])->middleware('idempotent');
            Route::post('/campaigns/{campaign}/publish', [PlanningController::class, 'publishCampaign']);
            Route::get('/recurring-schedules', [PlanningController::class, 'indexRecurring']);
            Route::post('/recurring-schedules', [PlanningController::class, 'storeRecurring'])->middleware('idempotent');
            Route::patch('/recurring-schedules/{schedule}', [PlanningController::class, 'updateRecurring']);
            Route::post('/recurring-schedules/{schedule}/stop', [PlanningController::class, 'stopRecurring']);
            Route::get('/favorites', [PlanningController::class, 'favorites']);
            Route::put('/favorites/{worker}', [PlanningController::class, 'addFavorite']);
            Route::delete('/favorites/{worker}', [PlanningController::class, 'removeFavorite']);

            // Finance — requester side (Phase 4). Worker pay is recorded only; RafGo never moves it (REQ-FIN-006).
            Route::get('/receivables', [RequesterFinanceController::class, 'receivables']);
            Route::get('/receivables/{receivable}', [RequesterFinanceController::class, 'receivable']);
            Route::post('/receivables/{receivable}/payments', [RequesterFinanceController::class, 'recordPayment'])->middleware('idempotent');
            Route::post('/receivables/{receivable}/payments/{payment}/void', [RequesterFinanceController::class, 'voidPayment']);
            Route::get('/finance/summary', [RequesterFinanceController::class, 'summary']);
            Route::get('/invoices', [RequesterFinanceController::class, 'invoices']);
            Route::get('/invoices/{invoice}', [RequesterFinanceController::class, 'invoice']);
            Route::get('/statement', [RequesterFinanceController::class, 'statement']);

            // Enterprise (Phase 5): budgets, approvals, catalog, imports, campaigns, reports.
            Route::get('/budgets', [BudgetController::class, 'index']);
            Route::post('/budgets', [BudgetController::class, 'store']);
            Route::get('/budgets/{budget}', [BudgetController::class, 'show']);
            Route::patch('/budgets/{budget}', [BudgetController::class, 'update']);
            Route::get('/approvals', [ApprovalController::class, 'index']);
            Route::post('/approvals/bulk', [ApprovalController::class, 'bulk']);
            Route::get('/approvals/{approval}', [ApprovalController::class, 'show']);
            Route::post('/approvals/{approval}/decision', [ApprovalController::class, 'decide']);
            Route::post('/approvals/{approval}/cancel', [ApprovalController::class, 'cancel']);
            Route::get('/approval-workflows', [ApprovalController::class, 'workflows']);
            Route::post('/approval-workflows', [ApprovalController::class, 'storeWorkflow']);
            Route::patch('/approval-workflows/{workflow}', [ApprovalController::class, 'updateWorkflow']);
            Route::get('/delegations', [ApprovalController::class, 'delegations']);
            Route::post('/delegations', [ApprovalController::class, 'storeDelegation']);
            Route::delete('/delegations/{delegation}', [ApprovalController::class, 'revokeDelegation']);
            Route::get('/brands', [CatalogController::class, 'brands']);
            Route::post('/brands', [CatalogController::class, 'storeBrand']);
            Route::get('/product-categories', [CatalogController::class, 'categories']);
            Route::post('/product-categories', [CatalogController::class, 'storeCategory']);
            Route::get('/products', [CatalogController::class, 'products']);
            Route::post('/products', [CatalogController::class, 'storeProduct']);
            Route::patch('/products/{product}', [CatalogController::class, 'updateProduct']);
            Route::post('/products/{product}/image', [CatalogController::class, 'productImage'])->middleware('throttle:uploads');
            Route::get('/api-keys', [CatalogController::class, 'apiKeys']);
            Route::post('/api-keys', [CatalogController::class, 'storeApiKey']);
            Route::delete('/api-keys/{key}', [CatalogController::class, 'revokeApiKey']);
            Route::get('/imports', [ImportController::class, 'index']);
            Route::post('/imports', [ImportController::class, 'store'])->middleware('throttle:uploads');
            Route::get('/imports/templates/{kind}', [ImportController::class, 'template'])->whereIn('kind', ['tasks', 'products']);
            Route::get('/imports/{import}', [ImportController::class, 'show']);
            Route::get('/campaigns', [CampaignController::class, 'index']);
            Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
            Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update']);
            Route::get('/reports/kpis', [ReportController::class, 'org']);
            Route::get('/reports/shelf', [ShelfReportController::class, 'index']);
            Route::get('/reports/shelf/stores/{store}', [ShelfReportController::class, 'store']);

            // Trust & engagement (Phase 6)
            Route::get('/tasks/{task}/assignments/{assignment}/rating', [TrustController::class, 'orgRating']);
            Route::post('/tasks/{task}/assignments/{assignment}/rating', [TrustController::class, 'orgRate']);
            Route::get('/ratings/summary', [TrustController::class, 'orgRatings']);
            Route::get('/disputes', [TrustController::class, 'orgDisputes']);
            Route::post('/disputes', [TrustController::class, 'orgOpen']);
            Route::get('/disputes/{dispute}', [TrustController::class, 'orgShow']);
            Route::post('/disputes/{dispute}/messages', [TrustController::class, 'orgMessage'])->middleware('throttle:uploads');
            Route::post('/disputes/{dispute}/appeal', [TrustController::class, 'orgAppeal']);
            Route::get('/workers/{worker}/passport', [AcademyController::class, 'orgPassport']);
            Route::put('/passport-visibility', [AcademyController::class, 'passportVisibility']);
            Route::get('/courses', [AcademyController::class, 'orgCourses']);
            Route::post('/courses', [AcademyController::class, 'orgCreate']);
            Route::get('/courses/{course}', [AcademyController::class, 'orgShow']);
            Route::patch('/courses/{course}', [AcademyController::class, 'orgUpdate']);
            Route::post('/courses/{course}/status', [AcademyController::class, 'orgStatus']);
            Route::get('/referral', [GrowthController::class, 'org']);
            Route::post('/referral/apply', [GrowthController::class, 'orgApply']);
        });

        // Messaging in the active context (Phase 6, REQ-MSG-001..003)
        Route::get('/conversations', [MessagingController::class, 'index']);
        Route::post('/conversations', [MessagingController::class, 'store'])->middleware('throttle:60,1');
        Route::get('/conversations/{conversation}/messages', [MessagingController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [MessagingController::class, 'send'])->middleware('throttle:60,1');
        Route::post('/conversations/{conversation}/read', [MessagingController::class, 'read']);
        Route::post('/conversations/{conversation}/report', [MessagingController::class, 'report'])->middleware('throttle:10,1');
        Route::match(['put', 'delete'], '/conversations/{conversation}/block', [MessagingController::class, 'block']);
        Route::post('/realtime/auth', [MessagingController::class, 'realtimeAuth']);
        Route::get('/me/referral', [GrowthController::class, 'mine']);
        Route::post('/me/referral/apply', [GrowthController::class, 'apply']);

        // Marketplace — worker side (Phase 2). Booking mutations require an Idempotency-Key (REQ-ASG-013).
        Route::middleware('ctx:worker')->group(function () {
            Route::get('/tasks/feed', [WorkerMarketController::class, 'feed']);
            Route::get('/tasks/{task}', [WorkerMarketController::class, 'show']);
            Route::get('/tasks/{task}/terms', [WorkerMarketController::class, 'terms']);
            Route::post('/tasks/{task}/bookings', [WorkerMarketController::class, 'book'])->middleware('idempotent');
            Route::post('/tasks/{task}/applications', [WorkerMarketController::class, 'apply'])->middleware('idempotent');
            Route::delete('/tasks/{task}/applications/mine', [WorkerMarketController::class, 'retractApplication']);
            Route::post('/tasks/{task}/waitlist', [WorkerMarketController::class, 'joinWaitlist']);
            Route::delete('/tasks/{task}/waitlist', [WorkerMarketController::class, 'leaveWaitlist']);
            Route::get('/me/offers', [WorkerMarketController::class, 'offers']);
            Route::post('/offers/{offer}/accept', [WorkerMarketController::class, 'acceptOffer'])->middleware('idempotent');
            Route::post('/offers/{offer}/decline', [WorkerMarketController::class, 'declineOffer']);
            Route::get('/me/assignments', [WorkerMarketController::class, 'assignments']);
            Route::post('/me/assignments/{assignment}/cancel', [WorkerMarketController::class, 'cancelAssignment'])->middleware('idempotent');

            // Field operations — worker side (Phase 3). Check-in and photos are idempotent by client_uuid (offline retries).
            Route::get('/me/assignments/{assignment}', [WorkerWorkController::class, 'show']);
            Route::post('/me/assignments/{assignment}/on-the-way', [WorkerWorkController::class, 'onTheWay']);
            Route::post('/me/assignments/{assignment}/check-in', [WorkerWorkController::class, 'checkIn']);
            Route::post('/me/assignments/{assignment}/photos', [WorkerWorkController::class, 'uploadPhoto']);
            Route::put('/me/assignments/{assignment}/form', [WorkerWorkController::class, 'saveDraft']);
            Route::post('/me/assignments/{assignment}/submit', [WorkerWorkController::class, 'submit']);
            Route::post('/me/assignments/{assignment}/extensions', [WorkerWorkController::class, 'requestExtension']);
            Route::post('/me/assignments/{assignment}/extensions/{extension}/decision', [WorkerWorkController::class, 'decideExtension']);

            // Finance — worker side (Phase 4): confirm receipt or dispute (REQ-FIN-004).
            Route::get('/me/receivables', [WorkerFinanceController::class, 'index']);
            Route::get('/me/receivables/{receivable}', [WorkerFinanceController::class, 'show']);
            Route::post('/me/receivables/{receivable}/confirmations', [WorkerFinanceController::class, 'confirm'])->middleware('idempotent');
            Route::post('/me/receivables/{receivable}/disputes', [WorkerFinanceController::class, 'dispute']);

            // Trust & engagement — worker side (Phase 6)
            Route::get('/me/assignments/{assignment}/rating', [TrustController::class, 'workerRating']);
            Route::post('/me/assignments/{assignment}/rating', [TrustController::class, 'workerRate']);
            Route::get('/me/ratings', [TrustController::class, 'myRatings']);
            Route::get('/me/disputes', [TrustController::class, 'myDisputes']);
            Route::post('/me/disputes', [TrustController::class, 'workerOpen']);
            Route::get('/me/disputes/{dispute}', [TrustController::class, 'workerShow']);
            Route::post('/me/disputes/{dispute}/messages', [TrustController::class, 'workerMessage'])->middleware('throttle:uploads');
            Route::post('/me/disputes/{dispute}/appeal', [TrustController::class, 'workerAppeal']);
            Route::get('/academy/courses', [AcademyController::class, 'catalog']);
            Route::get('/academy/courses/{course}', [AcademyController::class, 'course']);
            Route::post('/academy/courses/{course}/lessons/{lesson}/complete', [AcademyController::class, 'completeLesson']);
            Route::post('/academy/courses/{course}/attempts', [AcademyController::class, 'attempt']);
            Route::get('/me/certificates', [AcademyController::class, 'myCertificates']);
            Route::get('/me/passport', [AcademyController::class, 'myPassport']);
            Route::patch('/me/passport', [AcademyController::class, 'updatePassport']);
            Route::post('/me/portfolio', [AcademyController::class, 'addPortfolio'])->middleware('throttle:uploads');
        });

        Route::get('/me/notifications', [NotificationController::class, 'index']);
        Route::post('/me/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/me/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::get('/me/notification-preferences', [NotificationController::class, 'preferences']);
        Route::put('/me/notification-preferences', [NotificationController::class, 'updatePreferences']);

        Route::get('/retail-locations', [RetailLocationController::class, 'index']);
        Route::post('/retail-locations', [RetailLocationController::class, 'store'])->middleware('throttle:contributions');
        Route::get('/retail-locations/{location}', [RetailLocationController::class, 'show']);
        Route::post('/retail-locations/{location}/claims', [RetailLocationController::class, 'claim'])->middleware('ctx:organization');

        Route::prefix('/admin')->middleware('platform')->group(function () {
            Route::get('/verification/cases', [AdminVerificationController::class, 'index']);
            Route::get('/verification/cases/{case}', [AdminVerificationController::class, 'show']);
            Route::get('/verification/cases/{case}/documents/{document}', [AdminVerificationController::class, 'document']);
            Route::post('/verification/cases/{case}/decision', [AdminVerificationController::class, 'decide']);
            Route::get('/retail/queue', [AdminRetailController::class, 'queue']);
            Route::get('/retail/claims', [AdminRetailController::class, 'claims']);
            Route::post('/retail/locations/{location}/decision', [AdminRetailController::class, 'decide']);
            Route::post('/retail/merge', [AdminRetailController::class, 'merge']);
            Route::post('/retail/claims/{claim}/decision', [AdminRetailController::class, 'decideClaim']);
            Route::get('/settings', [AdminSettingsController::class, 'index']);
            Route::patch('/settings/{key}', [AdminSettingsController::class, 'update'])->where('key', '[a-z_.]+');
            Route::get('/audit', [AdminSettingsController::class, 'audit']);

            // Directory: registered companies and promoters (owner request)
            Route::get('/organizations', [AdminDirectoryController::class, 'organizations']);
            Route::get('/organizations/{id}', [AdminDirectoryController::class, 'organization']);
            Route::get('/promoters', [AdminDirectoryController::class, 'promoters']);
            Route::get('/promoters/{id}', [AdminDirectoryController::class, 'promoter']);

            // Platform finance (Phase 4)
            Route::get('/finance/overview', [AdminFinanceController::class, 'overview']);
            Route::get('/finance/commission-rules', [AdminFinanceController::class, 'rules']);
            Route::post('/finance/commission-rules', [AdminFinanceController::class, 'storeRule']);
            Route::post('/finance/commission-rules/{rule}/activate', [AdminFinanceController::class, 'activateRule']);
            Route::post('/finance/commission-rules/{rule}/retire', [AdminFinanceController::class, 'retireRule']);
            Route::post('/finance/billing-runs', [AdminFinanceController::class, 'billingRun']);
            Route::get('/finance/invoices', [AdminFinanceController::class, 'invoices']);
            Route::get('/finance/invoices/{invoice}', [AdminFinanceController::class, 'invoice']);
            Route::post('/finance/invoices/{invoice}/credit-notes', [AdminFinanceController::class, 'creditNote']);
            Route::get('/finance/collections', [AdminFinanceController::class, 'collections']);
            Route::post('/finance/collections', [AdminFinanceController::class, 'storeCollection'])->middleware('idempotent');
            Route::get('/finance/aging', [AdminFinanceController::class, 'aging']);
            Route::get('/finance/statement', [AdminFinanceController::class, 'statement']);
            Route::get('/finance/credit-limits', [AdminFinanceController::class, 'creditLimits']);
            Route::put('/finance/credit-limits/{org}', [AdminFinanceController::class, 'setCreditLimit']);
            Route::get('/finance/disputes', [AdminFinanceController::class, 'disputes']);
            Route::post('/finance/disputes/{dispute}/decision', [AdminFinanceController::class, 'decideDispute']);
            Route::get('/finance/receivables', [AdminFinanceController::class, 'receivables']);
            Route::post('/finance/receivables/{receivable}/write-offs', [AdminFinanceController::class, 'requestWriteOff']);
            Route::post('/finance/write-offs/{writeOff}/decision', [AdminFinanceController::class, 'decideWriteOff']);

            // Platform reports (Phase 5)
            Route::get('/reports/kpis', [ReportController::class, 'admin']);

            // Dispute Center, Risk Center, Academy, support, referrals, CRM (Phase 6)
            Route::get('/disputes', [AdminTrustController::class, 'disputes']);
            Route::get('/disputes/{dispute}', [AdminTrustController::class, 'dispute']);
            Route::post('/disputes/{dispute}/assign', [AdminTrustController::class, 'assign']);
            Route::post('/disputes/{dispute}/clarification', [AdminTrustController::class, 'clarify']);
            Route::post('/disputes/{dispute}/notes', [AdminTrustController::class, 'note']);
            Route::post('/disputes/{dispute}/decision', [AdminTrustController::class, 'decide']);
            Route::post('/disputes/{dispute}/enforcement', [AdminTrustController::class, 'enforce']);
            Route::post('/disputes/{dispute}/close', [AdminTrustController::class, 'close']);
            Route::get('/risk/signals', [AdminTrustController::class, 'signals']);
            Route::post('/risk/scan', [AdminTrustController::class, 'scan']);
            Route::post('/risk/signals/{signal}/dismiss', [AdminTrustController::class, 'dismiss'])->whereNumber('signal');
            Route::get('/risk/cases', [AdminTrustController::class, 'cases']);
            Route::post('/risk/cases', [AdminTrustController::class, 'openCase']);
            Route::get('/risk/cases/{case}', [AdminTrustController::class, 'showCase']);
            Route::post('/risk/cases/{case}/actions', [AdminTrustController::class, 'caseAction']);
            Route::get('/portfolio', [AdminTrustController::class, 'portfolio']);
            Route::post('/portfolio/{item}/decision', [AdminTrustController::class, 'decidePortfolio']);
            Route::get('/academy/courses', [AcademyController::class, 'adminCourses']);
            Route::post('/academy/courses', [AcademyController::class, 'adminCreate']);
            Route::get('/academy/courses/{course}', [AcademyController::class, 'adminShow']);
            Route::patch('/academy/courses/{course}', [AcademyController::class, 'adminUpdate']);
            Route::post('/academy/courses/{course}/status', [AcademyController::class, 'adminStatus']);
            Route::post('/academy/certificates/{code}/revoke', [AcademyController::class, 'revoke']);
            Route::get('/support/conversations', [MessagingController::class, 'supportIndex']);
            Route::get('/support/conversations/{conversation}/messages', [MessagingController::class, 'supportMessages']);
            Route::post('/support/conversations/{conversation}/messages', [MessagingController::class, 'supportSend']);
            Route::post('/support/conversations/{conversation}/close', [MessagingController::class, 'supportClose']);
            Route::get('/referral-programs', [GrowthController::class, 'programs']);
            Route::post('/referral-programs', [GrowthController::class, 'storeProgram']);
            Route::post('/referral-programs/{program}/status', [GrowthController::class, 'programStatus']);
            Route::get('/referrals', [GrowthController::class, 'referralsAdmin']);
            Route::post('/referrals/{referral}/review', [GrowthController::class, 'review']);
            Route::post('/referral-rewards/{reward}/fulfil', [GrowthController::class, 'fulfil']);
            Route::get('/crm/leads', [GrowthController::class, 'leads']);
            Route::post('/crm/leads', [GrowthController::class, 'storeLead']);
            Route::get('/crm/leads/{lead}', [GrowthController::class, 'lead']);
            Route::patch('/crm/leads/{lead}', [GrowthController::class, 'updateLead']);
            Route::post('/crm/leads/{lead}/actions', [GrowthController::class, 'leadAction']);
            Route::post('/crm/offers/{offer}/status', [GrowthController::class, 'offerStatus']);
        });
    });
});

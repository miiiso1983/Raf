<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\RetailNetwork\Http\Controllers\AdminRetailController;
use App\Modules\RetailNetwork\Http\Controllers\RetailLocationController;
use App\Modules\Settings\Http\Controllers\AdminSettingsController;
use App\Modules\Tenancy\Http\Controllers\BranchController;
use App\Modules\Tenancy\Http\Controllers\MemberController;
use App\Modules\Tenancy\Http\Controllers\OrganizationController;
use App\Modules\Verification\Http\Controllers\AdminVerificationController;
use App\Modules\Workers\Http\Controllers\WorkerProfileController;
use Illuminate\Support\Facades\Route;

/*
 | RafGo API v1 — contract: packages/api-contract/openapi.yaml, conventions: docs/API_SPECIFICATION.md.
 | Every authenticated route resolves the active context server-side (ctx middleware).
 */
Route::prefix('v1')->group(function () {
    Route::get('/meta/governorates', fn () => response()->json(['data' => DB::table('governorates')->orderBy('id')->get()->map(fn ($g) => ['code' => $g->code, 'name' => json_decode($g->name, true)])]));
    Route::get('/meta/skills', fn () => response()->json(['data' => DB::table('skills')->orderBy('id')->get()->map(fn ($s) => ['key' => $s->key, 'name' => json_decode($s->name, true)])]));

    Route::middleware('throttle:otp')->group(function () {
        Route::post('/auth/otp/request', [AuthController::class, 'requestOtp']);
        Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp']);
    });

    Route::middleware(['auth:sanctum', 'ctx'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/mfa/setup', [MfaController::class, 'setup']);
        Route::post('/auth/mfa/confirm', [MfaController::class, 'confirm']);
        Route::post('/auth/mfa/verify', [MfaController::class, 'verify'])->middleware('throttle:otp');

        Route::get('/me', [MeController::class, 'show']);
        Route::patch('/me', [MeController::class, 'update']);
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
        });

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
        });
    });
});

<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BatchReviewController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FieldTrainerController;
use App\Http\Controllers\FieldVerificationController;
use App\Http\Controllers\GpClusterAssignmentController;
use App\Http\Controllers\GpClusterConfigController;
use App\Http\Controllers\GpClusterController;
use App\Http\Controllers\GpClusterDashboardController;
use App\Http\Controllers\GpClusterReportController;
use App\Http\Controllers\MasterDataController;
use App\Http\Controllers\ParticipantController;
use App\Http\Controllers\ParticipantFeedbackController;
use App\Http\Controllers\ParticipantAssessmentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RolePermissionController;
use App\Http\Controllers\SystemSettingController;
use App\Http\Controllers\TotBatchController;
use App\Http\Controllers\TrainingBatchController;
use App\Http\Controllers\TrainingModuleController;
use App\Http\Controllers\TrainingUploadController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\VenueController;
use App\Http\Middleware\CheckActiveUser;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OneDriveController;

/*
|--------------------------------------------------------------------------
| Public Landing Page Route
|--------------------------------------------------------------------------
*/
Route::get('/', [LandingPageController::class, 'index'])->name('welcome');

/*
|--------------------------------------------------------------------------
| Guest Authentication Routes
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');

    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1')
        ->name('password.update');
});

/*
|--------------------------------------------------------------------------
| Authenticated Application Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', CheckActiveUser::class])->group(function () {
    // Logout
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/home', fn () => redirect()->route('dashboard'))->name('home');

    // Profile & Password Management
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    // Master Data & Cascading AJAX Endpoints
    Route::get('/master-data', [MasterDataController::class, 'index'])->name('master-data.index');
    Route::get('/api/districts/{district}/blocks', [MasterDataController::class, 'getBlocks'])->name('api.districts.blocks');
    Route::get('/api/blocks/{block}/gram-panchayats', [MasterDataController::class, 'getGramPanchayats'])->name('api.blocks.gps');
    Route::get('/api/districts/{district}/gp-clusters', [MasterDataController::class, 'getGpClusters'])->name('api.districts.gp-clusters');
    Route::get('/api/trainers', [TrainingBatchController::class, 'getTrainersByDistrict'])->name('api.trainers');

    // Curriculum Modules Management
    Route::resource('modules', TrainingModuleController::class)->except(['show']);

    // Certified Venues Management
    Route::resource('venues', VenueController::class)->except(['show']);

    // Training Batches
    Route::resource('batches', TrainingBatchController::class);
    Route::post('/batches/{batch}/submit', [TrainingBatchController::class, 'submitForReview'])->name('batches.submit');

    // Form 2 Participant Attendance Transcription & Bulk Upload
    Route::get('/batches/{batch}/attendance', [AttendanceController::class, 'show'])->name('batches.attendance.show');
    Route::post('/batches/{batch}/attendance', [AttendanceController::class, 'update'])->name('batches.attendance.update');
    Route::post('/batches/{batch}/participants', [AttendanceController::class, 'addParticipant'])->name('batches.participants.store');
    Route::post('/batches/{batch}/participants/bulk-upload', [AttendanceController::class, 'bulkUpload'])->name('batches.participants.bulk-upload');
    Route::get('/batches/{batch}/participants/template', [AttendanceController::class, 'downloadTemplate'])->name('batches.participants.template');

    // Field Trainer TOT (Training of Trainers - 1-Day Batch & Attendance)
    Route::get('/trainers/tot', [TotBatchController::class, 'index'])->name('trainers.tot.index');
    Route::post('/trainers/tot', [TotBatchController::class, 'store'])->name('trainers.tot.store');
    Route::get('/trainers/tot/{totBatch}', [TotBatchController::class, 'show'])->name('trainers.tot.show');
    Route::put('/trainers/tot/{totBatch}', [TotBatchController::class, 'update'])->name('trainers.tot.update');
    Route::delete('/trainers/tot/{totBatch}', [TotBatchController::class, 'destroy'])->name('trainers.tot.destroy');
    Route::post('/trainers/tot/{totBatch}/trainers', [TotBatchController::class, 'enrollTrainers'])->name('trainers.tot.enroll');
    Route::delete('/trainers/tot/{totBatch}/trainers/{fieldTrainer}', [TotBatchController::class, 'removeTrainer'])->name('trainers.tot.remove-trainer');
    Route::post('/trainers/tot/{totBatch}/attendance', [TotBatchController::class, 'saveAttendance'])->name('trainers.tot.attendance');

    // Field Trainer Management (DLC, PMU, Super Admin)
    Route::get('/trainers', [FieldTrainerController::class, 'index'])->name('trainers.index');
    Route::get('/trainers/create', [FieldTrainerController::class, 'create'])->name('trainers.create');
    Route::post('/trainers', [FieldTrainerController::class, 'store'])->name('trainers.store');
    Route::get('/trainers/{trainer}/edit', [FieldTrainerController::class, 'edit'])->name('trainers.edit');
    Route::put('/trainers/{trainer}', [FieldTrainerController::class, 'update'])->name('trainers.update');
    Route::get('/trainers/{trainer}/file/{type}', [FieldTrainerController::class, 'downloadFile'])->name('trainers.file');
    Route::match(['post', 'patch'], '/trainers/{trainer}/toggle-status', [FieldTrainerController::class, 'toggleStatus'])->name('trainers.toggle-status');

    // Participants Directory & Registration
    Route::get('/participants', [ParticipantController::class, 'index'])->name('participants.index');
    Route::post('/participants', [ParticipantController::class, 'store'])->name('participants.store');
    Route::post('/participants/import', [ParticipantController::class, 'import'])->name('participants.import');
    Route::get('/participants/template', [ParticipantController::class, 'downloadTemplate'])->name('participants.template');
    Route::put('/participants/{participant}', [ParticipantController::class, 'update'])->name('participants.update');
    Route::delete('/participants/{participant}', [ParticipantController::class, 'destroy'])->name('participants.destroy');
    Route::post('/participants/{id}/restore', [ParticipantController::class, 'restore'])->name('participants.restore');

    // Evidence Upload Center & Private File Streaming
    Route::get('/batches/{batch}/evidence', [TrainingUploadController::class, 'index'])->name('batches.evidence.index');
    Route::post('/batches/{batch}/evidence', [TrainingUploadController::class, 'store'])->name('batches.evidence.store');
    Route::post('/batches/{batch}/evidence/upload-session', [TrainingUploadController::class, 'createUploadSession'])->name('batches.evidence.upload-session');
    Route::post('/batches/{batch}/evidence/complete-upload', [TrainingUploadController::class, 'completeDirectUpload'])->name('batches.evidence.complete-upload');
    Route::put('/evidence/{upload}', [TrainingUploadController::class, 'update'])->name('evidence.update');
    Route::post('/evidence/{upload}/upload-session', [TrainingUploadController::class, 'createReplaceUploadSession'])->name('evidence.upload-session');
    Route::post('/evidence/{upload}/complete-upload', [TrainingUploadController::class, 'completeDirectReplace'])->name('evidence.complete-upload');
    Route::delete('/evidence/{upload}', [TrainingUploadController::class, 'destroy'])->name('evidence.destroy');
    Route::get('/evidence/{upload}/download', [TrainingUploadController::class, 'download'])->name('evidence.download');

    // Form 3 Part C Summary & Form 1 Feedback Metrics
    Route::post('/batches/{batch}/summary', [TrainingUploadController::class, 'saveSummary'])->name('batches.summary.store');
    Route::post('/batches/{batch}/feedback', [TrainingUploadController::class, 'saveFeedback'])->name('batches.feedback.store');

    // Form 1 Participant Feedback Module (Physical Form Transcription)
    Route::get('/feedback', [ParticipantFeedbackController::class, 'index'])->name('feedback.index');
    Route::get('/batches/{batch}/feedback-forms', [ParticipantFeedbackController::class, 'showBatch'])->name('feedback.batch');
    Route::post('/batches/{batch}/participants/{batchParticipant}/feedback', [ParticipantFeedbackController::class, 'store'])->name('feedback.store');
    Route::delete('/batches/{batch}/feedback-forms/{feedback}', [ParticipantFeedbackController::class, 'destroy'])->name('feedback.destroy');

    // Pre & Post Assessment Module (Part A & Part B Transcription)
    Route::get('/assessments', [ParticipantAssessmentController::class, 'index'])->name('assessments.index');
    Route::get('/batches/{batch}/assessments', [ParticipantAssessmentController::class, 'showBatch'])->name('assessments.batch');
    Route::post('/batches/{batch}/participants/{batchParticipant}/assessments', [ParticipantAssessmentController::class, 'store'])->name('assessments.store');
    Route::delete('/batches/{batch}/assessments/{assessment}', [ParticipantAssessmentController::class, 'destroy'])->name('assessments.destroy');

    // Review & Verification Queue
    Route::get('/reviews', [BatchReviewController::class, 'index'])->name('reviews.index');
    Route::post('/batches/{batch}/reviews', [BatchReviewController::class, 'store'])->name('batches.reviews.store');

    // Independent Field Monitoring
    Route::get('/verifications', [FieldVerificationController::class, 'index'])->name('verifications.index');
    Route::get('/verifications/create', [FieldVerificationController::class, 'create'])->name('verifications.create');
    Route::post('/verifications', [FieldVerificationController::class, 'store'])->name('verifications.store');

    // Reports & Exports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/csv', [ReportController::class, 'exportCsv'])->name('reports.export.csv');

    // GP Cluster Management Module
    Route::prefix('gp-clusters')->name('gp-clusters.')->group(function () {
        Route::get('/', [GpClusterDashboardController::class, 'index'])->name('dashboard');
        Route::get('/list', [GpClusterController::class, 'index'])->name('index');
        Route::get('/create', [GpClusterController::class, 'create'])->name('create');
        Route::post('/', [GpClusterController::class, 'store'])->name('store');

        Route::get('/api/districts/{district}/gps', [GpClusterController::class, 'getDistrictGps'])->name('api.district-gps');

        // Automatic Cluster Generation & Preview
        Route::get('/auto-generate', [GpClusterController::class, 'autoGenerateForm'])->name('auto-generate');
        Route::post('/auto-generate/preview', [GpClusterController::class, 'autoGeneratePreview'])->name('auto-generate.preview');
        Route::post('/auto-generate/confirm', [GpClusterController::class, 'autoGenerateConfirm'])->name('auto-generate.confirm');

        // GP Assignment Management
        Route::get('/assignments', [GpClusterAssignmentController::class, 'index'])->name('assignments');
        Route::post('/assignments', [GpClusterAssignmentController::class, 'assignGp'])->name('assignments.store');

        // Cluster Reports & Exports
        Route::get('/reports', [GpClusterReportController::class, 'index'])->name('reports');
        Route::get('/reports/export/excel', [GpClusterReportController::class, 'exportExcel'])->name('reports.export.excel');
        Route::get('/reports/export/csv', [GpClusterReportController::class, 'exportCsv'])->name('reports.export.csv');

        // District-wise Cluster Configuration
        Route::get('/configuration', [GpClusterConfigController::class, 'index'])->name('config');
        Route::put('/configuration/{target}', [GpClusterConfigController::class, 'updateTarget'])->name('config.update');
        Route::post('/configuration/import-excel', [GpClusterConfigController::class, 'importExcel'])->name('config.import');

        // Individual Cluster Details, Edit, Status & GP Operations (wildcard placed after static routes)
        Route::get('/{gpCluster}', [GpClusterController::class, 'show'])->name('show');
        Route::get('/{gpCluster}/edit', [GpClusterController::class, 'edit'])->name('edit');
        Route::put('/{gpCluster}', [GpClusterController::class, 'update'])->name('update');
        Route::delete('/{gpCluster}', [GpClusterController::class, 'destroy'])->name('destroy');
        Route::post('/{gpCluster}/toggle-status', [GpClusterController::class, 'toggleStatus'])->name('toggle-status');
        Route::put('/{gpCluster}/allocations', [GpClusterController::class, 'updateAllocations'])->name('allocations.update');
        Route::post('/{gpCluster}/gps/assign', [GpClusterController::class, 'assignOpenSlot'])->name('gps.assign');
        Route::delete('/{gpCluster}/gps/{gramPanchayat}', [GpClusterController::class, 'removeGp'])->name('gps.remove');
        Route::post('/{gpCluster}/gps/replace', [GpClusterController::class, 'replaceGp'])->name('gps.replace');
    });

    // User Management
    Route::post('/users/sync-dlc', [UserController::class, 'syncDlcCoordinators'])->name('users.sync-dlc');
    Route::resource('users', UserController::class)->except(['show']);
    Route::post('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle-status');

    // Roles & Permissions Governance
    Route::get('/roles/matrix', [RolePermissionController::class, 'matrix'])->name('roles.matrix');
    Route::resource('roles', RolePermissionController::class)->except(['show']);
    Route::get('/roles/{role}/permissions', [RolePermissionController::class, 'edit'])->name('roles.permissions.edit');
    Route::put('/roles/{role}/permissions', [RolePermissionController::class, 'update'])->name('roles.permissions.update');

    // Audit Logs
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

    // System Settings
    Route::get('/settings', [SystemSettingController::class, 'index'])->name('settings.index');
    Route::post('/settings', [SystemSettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/tier-capacities', [SystemSettingController::class, 'updateTierCapacities'])->name('settings.tier-capacities.update');

    Route::get('/onedrive/login', [OneDriveController::class, 'redirectToProvider'])->name('onedrive.login');
    Route::get('/onedrive/callback', [OneDriveController::class, 'handleCallback'])->name('onedrive.callback');
    Route::get('/onedrive/preview', [OneDriveController::class, 'previewFiles'])->name('onedrive.preview');
});

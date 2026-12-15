<?php

use App\Http\Controllers\Admin\AiSettingController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\PatientController as AdminPatientController;
use App\Http\Controllers\Admin\PptTemplateController as AdminPptTemplateController;
use App\Http\Controllers\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Admin\SoapRecordController as AdminSoapRecordController;
use App\Http\Controllers\Admin\SystemSettingController as AdminSystemSettingController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Doctor\DashboardController as DoctorDashboardController;
use App\Http\Controllers\Doctor\ProfileController as DoctorProfileController;
use App\Http\Controllers\Doctor\SoapController as DoctorSoapController;
use App\Http\Controllers\Doctor\SoapReviewController as DoctorSoapReviewController;
use App\Http\Controllers\FileController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route(Auth::user()->dashboardRouteName());
    }

    return redirect()->route('login');
})->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

Route::middleware(['auth', 'active'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Akses file privat yang terotorisasi
    Route::prefix('files')->name('files.')->group(function (): void {
        Route::get('/attachments/{attachment}/preview', [FileController::class, 'previewAttachment'])->name('attachments.preview');
        Route::get('/attachments/{attachment}/download', [FileController::class, 'downloadAttachment'])->name('attachments.download');
        Route::get('/ppt-exports/{pptExport}/preview', [FileController::class, 'previewPptExport'])->name('ppt-exports.preview');
        Route::get('/ppt-exports/{pptExport}/download', [FileController::class, 'downloadPptExport'])->name('ppt-exports.download');
        Route::delete('/ppt-exports/{pptExport}', [FileController::class, 'destroyPptExport'])->name('ppt-exports.destroy');
        Route::get('/ppt-templates/{pptTemplate}/preview', [FileController::class, 'previewPptTemplate'])->name('ppt-templates.preview');
        Route::get('/ppt-templates/{pptTemplate}/download', [FileController::class, 'downloadPptTemplate'])->name('ppt-templates.download');
        Route::get('/ppt-templates/sample/download', [FileController::class, 'downloadSampleTemplate'])->name('ppt-templates.sample');
        Route::get('/hospital-logo', [FileController::class, 'hospitalLogo'])->name('hospital-logo');
    });

    // Panel Admin
    Route::prefix('admin')->name('admin.')->middleware('role:admin')->group(function (): void {
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

        Route::resource('users', AdminUserController::class)->except(['show']);
        Route::patch('/users/{user}/toggle-status', [AdminUserController::class, 'toggleStatus'])->name('users.toggle-status');
        Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword'])->name('users.reset-password');

        Route::resource('patients', AdminPatientController::class);

        Route::get('/soap-records', [AdminSoapRecordController::class, 'index'])->name('soap-records.index');
        Route::get('/soap-records/{soapRecord}', [AdminSoapRecordController::class, 'show'])->name('soap-records.show');
        Route::delete('/soap-records/{soapRecord}', [AdminSoapRecordController::class, 'destroy'])->name('soap-records.destroy');

        Route::get('/ppt-templates', [AdminPptTemplateController::class, 'index'])->name('ppt-templates.index');
        Route::get('/ppt-templates/{pptTemplate}/edit', [AdminPptTemplateController::class, 'edit'])->name('ppt-templates.edit');
        Route::put('/ppt-templates/{pptTemplate}', [AdminPptTemplateController::class, 'update'])->name('ppt-templates.update');
        Route::patch('/ppt-templates/{pptTemplate}/activate', [AdminPptTemplateController::class, 'activate'])->name('ppt-templates.activate');

        Route::get('/ai-settings', [AiSettingController::class, 'index'])->name('ai-settings.index');
        Route::put('/ai-settings', [AiSettingController::class, 'update'])->name('ai-settings.update');
        Route::post('/ai-settings/test-connection', [AiSettingController::class, 'testConnection'])->name('ai-settings.test-connection');

        Route::get('/reports', [AdminReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export-csv', [AdminReportController::class, 'exportCsv'])->name('reports.export-csv');

        Route::get('/system-settings', [AdminSystemSettingController::class, 'index'])->name('system-settings.index');
        Route::put('/system-settings', [AdminSystemSettingController::class, 'update'])->name('system-settings.update');
    });

    // Panel Dokter
    Route::prefix('dokter')->name('doctor.')->middleware('role:dokter')->group(function (): void {
        Route::get('/dashboard', [DoctorDashboardController::class, 'index'])->name('dashboard');

        Route::get('/soap', [DoctorSoapController::class, 'index'])->name('soap.index');
        Route::get('/soap/create', [DoctorSoapController::class, 'create'])->name('soap.create');
        Route::post('/soap/parse-notes', [DoctorSoapController::class, 'parseNotes'])->name('soap.parse-notes');
        Route::post('/soap/extract-ocr', [DoctorSoapController::class, 'extractOcr'])->name('soap.extract-ocr');
        Route::post('/soap/extract-exams', [DoctorSoapController::class, 'extractExams'])->name('soap.extract-exams');
        Route::post('/soap/generate-assessment', [DoctorSoapController::class, 'generateAssessment'])->name('soap.generate-assessment');
        Route::post('/soap/upload-generate', [DoctorSoapController::class, 'storeFromOcr'])->name('soap.upload-generate');
        Route::post('/soap', [DoctorSoapController::class, 'store'])->name('soap.store');
        Route::get('/soap/{soapRecord}', [DoctorSoapController::class, 'show'])->name('soap.show');
        Route::get('/soap/{soapRecord}/edit', [DoctorSoapController::class, 'edit'])->name('soap.edit');
        Route::put('/soap/{soapRecord}', [DoctorSoapController::class, 'update'])->name('soap.update');
        Route::delete('/soap/{soapRecord}', [DoctorSoapController::class, 'destroy'])->name('soap.destroy');

        Route::get('/soap/{soapRecord}/review', [DoctorSoapReviewController::class, 'show'])->name('soap.review');
        Route::post('/soap/{soapRecord}/process-ai', [DoctorSoapReviewController::class, 'processAi'])->name('soap.process-ai');
        Route::post('/soap/{soapRecord}/review/save-draft', [DoctorSoapReviewController::class, 'saveDraft'])->name('soap.review.save-draft');
        Route::post('/soap/{soapRecord}/review/approve', [DoctorSoapReviewController::class, 'approve'])->name('soap.review.approve');
        Route::post('/soap/{soapRecord}/review/cancel', [DoctorSoapReviewController::class, 'cancel'])->name('soap.review.cancel');
        Route::post('/soap/{soapRecord}/generate-ppt', [DoctorSoapReviewController::class, 'generatePpt'])->name('soap.generate-ppt');

        Route::get('/profile', [DoctorProfileController::class, 'edit'])->name('profile.edit');
        Route::put('/profile', [DoctorProfileController::class, 'update'])->name('profile.update');
        Route::put('/profile/password', [DoctorProfileController::class, 'updatePassword'])->name('profile.password');
    });
});

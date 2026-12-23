<?php

use App\Http\Controllers\AdminLogoutController;
use App\Http\Controllers\AdminWorkspaceController;
use App\Http\Controllers\UiMobileSandboxController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/setup', fn () => response()->view('setup')->header('Cache-Control', 'no-store, private'))
    ->middleware('setup.pending')
    ->name('setup');

Route::withoutMiddleware([
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
])->group(function (): void {
    Route::view('/', 'app')->name('home');
    Route::view('/login', 'app')->name('login');
    Route::get('/ui-mobile/{path?}', UiMobileSandboxController::class)->where('path', '.*')->name('ui-mobile');
});

Route::middleware(['auth:web', 'account.active', 'auth.session'])->group(function (): void {
    Route::view('/driver/beranda', 'app')->middleware('role:driver')->name('driver.live-home');
    Route::view('/driver/layanan', 'app')->middleware('role:driver')->name('driver.live-service');
    Route::view('/driver/{path?}', 'app')->middleware('role:driver')->where('path', '.*')->name('driver');
    Route::view('/user/beranda', 'app')->middleware('role:user')->name('user.live-home');
    Route::view('/user/{path?}', 'app')->middleware('role:user')->where('path', '.*')->name('user-portal');
    Route::get('/review/{path?}', [AdminWorkspaceController::class, 'legacy'])->middleware('role:ga,it')->where('path', '.*')->name('review-portal');
    Route::post('/admin/logout', AdminLogoutController::class)->middleware('role:ga,it,security')->name('admin.logout');
    Route::middleware('role:ga,it')->group(function (): void {
        Route::get('/admin/{role}/locations/create', [AdminWorkspaceController::class, 'createLocation'])->whereIn('role', ['it', 'ga'])->name('admin.locations.create');
        Route::get('/admin/{role}/locations/{location}/edit', [AdminWorkspaceController::class, 'editLocation'])->whereIn('role', ['it', 'ga'])->whereNumber('location')->name('admin.locations.edit');
        Route::get('/admin/{role}/locations/{location}', [AdminWorkspaceController::class, 'showLocation'])->whereIn('role', ['it', 'ga'])->whereNumber('location')->name('admin.locations.show');
        Route::get('/admin/{role}/attendance/{attendance}', [AdminWorkspaceController::class, 'attendanceDetail'])->whereIn('role', ['it', 'ga'])->whereNumber('attendance')->name('admin.attendance.show');
        Route::get('/admin/{role}/reports/attendance/{attendance}', [AdminWorkspaceController::class, 'reportDetail'])->whereIn('role', ['it', 'ga'])->whereNumber('attendance')->name('admin.reports.show');
        Route::get('/admin/{role}/reports/monthly/{driver}', [AdminWorkspaceController::class, 'monthlyReportDetail'])->whereIn('role', ['it', 'ga'])->whereNumber('driver')->name('admin.reports.monthly.show');
        Route::get('/admin/{role}/reports/monthly/{driver}/sessions/{attendance}', [AdminWorkspaceController::class, 'monthlyReportSession'])
            ->whereIn('role', ['it', 'ga'])->whereNumber(['driver', 'attendance'])->name('admin.reports.monthly.session');
        Route::get('/admin/{role}/report-schedules/daily/preview', [AdminWorkspaceController::class, 'dailyEmailPreview'])->whereIn('role', ['it', 'ga'])->name('admin.reports.daily.email-preview');
        Route::get('/admin/{role}/report-schedules/monthly/preview', [AdminWorkspaceController::class, 'monthlyEmailPreview'])->whereIn('role', ['it', 'ga'])->name('admin.reports.monthly.email-preview');
        Route::get('/admin/{role}/report-schedules/monthly/workbook', [AdminWorkspaceController::class, 'monthlyEmailWorkbook'])->whereIn('role', ['it', 'ga'])->name('admin.reports.monthly.email-workbook');
    });
    Route::get('/admin/{role}/{section?}', AdminWorkspaceController::class)
        ->middleware('role:ga,it,security')->whereIn('role', ['it', 'ga', 'security'])
        ->where('section', '[a-z-]+')->name('admin.workspace');
});

<?php

use App\Http\Controllers\Api\V1\AccountProfileController;
use App\Http\Controllers\Api\V1\ActiveWorkSessionController;
use App\Http\Controllers\Api\V1\AdminAccountController;
use App\Http\Controllers\Api\V1\AdminAttendanceController;
use App\Http\Controllers\Api\V1\AdminAttendanceCorrectionController;
use App\Http\Controllers\Api\V1\AdminAttendanceDetailController;
use App\Http\Controllers\Api\V1\AdminAttendanceReportController;
use App\Http\Controllers\Api\V1\AdminAuditLogController;
use App\Http\Controllers\Api\V1\AdminDatabaseSettingsController;
use App\Http\Controllers\Api\V1\AdminOverviewController;
use App\Http\Controllers\Api\V1\ApiStatusController;
use App\Http\Controllers\Api\V1\AttendanceHistoryController;
use App\Http\Controllers\Api\V1\AuthSessionController;
use App\Http\Controllers\Api\V1\ClockInController;
use App\Http\Controllers\Api\V1\DriverMasterController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\MessClockOutController;
use App\Http\Controllers\Api\V1\PassengerMasterController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\ReportScheduleController;
use App\Http\Controllers\Api\V1\ReturnDriveInController;
use App\Http\Controllers\Api\V1\RolePermissionController;
use App\Http\Controllers\Api\V1\SecurityClockOutController;
use App\Http\Controllers\Api\V1\SetupWizardController;
use App\Http\Controllers\Api\V1\SmtpSettingsController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Middleware\EnsureAttendanceActor;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    $retiredAttendance = static function (): never {
        abort(410, 'Alur absensi lama tidak tersedia. Muat ulang aplikasi.');
    };

    Route::prefix('setup')->name('setup.')->middleware(['web', 'setup.pending'])->group(function (): void {
        Route::get('status', [SetupWizardController::class, 'status'])->name('status');
        Route::post('database/test', [SetupWizardController::class, 'testDatabase'])->middleware('throttle:drivehub-setup')->name('database.test');
        Route::post('database/configure', [SetupWizardController::class, 'configureDatabase'])->middleware('throttle:drivehub-setup')->name('database.configure');
        Route::post('smtp/test', [SetupWizardController::class, 'testSmtp'])->middleware('throttle:drivehub-setup')->name('smtp.test');
        Route::post('smtp', [SetupWizardController::class, 'saveSmtp'])->middleware('throttle:drivehub-setup')->name('smtp.save');
        Route::post('complete', [SetupWizardController::class, 'complete'])->middleware('throttle:drivehub-setup')->name('complete');
        Route::post('close', [SetupWizardController::class, 'closeReopen'])->middleware('throttle:drivehub-setup')->name('close');
    });
    Route::prefix('admin/settings/smtp')->name('admin.smtp.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:it'])->group(function (): void {
        Route::get('/', [SmtpSettingsController::class, 'show'])->name('show');
        Route::put('/', [SmtpSettingsController::class, 'update'])->middleware('throttle:20,1')->name('update');
        Route::post('test', [SmtpSettingsController::class, 'test'])->middleware('throttle:6,1')->name('test');
    });
    Route::prefix('admin/settings/database')->name('admin.database.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:it'])->group(function (): void {
        Route::get('/', [AdminDatabaseSettingsController::class, 'show'])->name('show');
        Route::post('test', [AdminDatabaseSettingsController::class, 'test'])->middleware('throttle:15,1')->name('test');
        Route::put('connection', [AdminDatabaseSettingsController::class, 'updateConnection'])->middleware('throttle:6,1')->name('connection.update');
        Route::get('backup', [AdminDatabaseSettingsController::class, 'backup'])->middleware('throttle:10,1')->name('backup');
        Route::post('import', [AdminDatabaseSettingsController::class, 'import'])->middleware('throttle:5,1')->name('import');
        Route::post('demo', [AdminDatabaseSettingsController::class, 'seedDemo'])->middleware('throttle:6,1')->name('demo');
        Route::post('clear', [AdminDatabaseSettingsController::class, 'clear'])->middleware('throttle:6,1')->name('clear');
        Route::post('open-wizard', [AdminDatabaseSettingsController::class, 'openWizard'])->middleware('throttle:10,1')->name('open-wizard');
    });
    Route::prefix('admin/settings/report-schedules')->name('admin.report-schedules.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('/', [ReportScheduleController::class, 'index'])->name('index');
        Route::put('{frequency}', [ReportScheduleController::class, 'update'])->whereIn('frequency', ['daily', 'monthly'])->middleware('throttle:20,1')->name('update');
        Route::get('deliveries', [ReportScheduleController::class, 'deliveries'])->name('deliveries');
        Route::post('{frequency}/test', [ReportScheduleController::class, 'sendTest'])->whereIn('frequency', ['daily', 'monthly'])->middleware('throttle:5,1,report-test')->name('test');
    });
    Route::prefix('master/drivers')->name('drivers.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('options/{type}', [DriverMasterController::class, 'options'])->whereIn('type', ['accounts', 'vehicles'])->name('options');
        Route::get('/', [DriverMasterController::class, 'index'])->name('index');
        Route::post('/', [DriverMasterController::class, 'store'])->name('store');
        Route::get('{driver}', [DriverMasterController::class, 'show'])->whereNumber('driver')->name('show');
        Route::put('{driver}', [DriverMasterController::class, 'update'])->whereNumber('driver')->name('update');
        Route::delete('{driver}', [DriverMasterController::class, 'destroy'])->whereNumber('driver')->name('destroy');
    });
    Route::prefix('master/passengers')->name('passengers.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('options/{type}', [PassengerMasterController::class, 'options'])->whereIn('type', ['accounts', 'drivers'])->name('options');
        Route::get('/', [PassengerMasterController::class, 'index'])->name('index');
        Route::post('/', [PassengerMasterController::class, 'store'])->name('store');
        Route::get('{passenger}', [PassengerMasterController::class, 'show'])->whereNumber('passenger')->name('show');
        Route::put('{passenger}', [PassengerMasterController::class, 'update'])->whereNumber('passenger')->name('update');
        Route::delete('{passenger}', [PassengerMasterController::class, 'destroy'])->whereNumber('passenger')->name('destroy');
    });
    Route::prefix('master/vehicles')->name('vehicles.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('/', [VehicleController::class, 'index'])->name('index');
        Route::post('/', [VehicleController::class, 'store'])->name('store');
        Route::get('/{vehicle}', [VehicleController::class, 'show'])->whereNumber('vehicle')->name('show');
        Route::put('/{vehicle}', [VehicleController::class, 'update'])->whereNumber('vehicle')->name('update');
        Route::delete('/{vehicle}', [VehicleController::class, 'destroy'])->whereNumber('vehicle')->name('destroy');
    });
    Route::prefix('master/locations')->name('locations.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('/', [LocationController::class, 'index'])->name('index');
        Route::post('/', [LocationController::class, 'store'])->name('store');
        Route::get('/{location}', [LocationController::class, 'show'])->whereNumber('location')->name('show');
        Route::put('/{location}', [LocationController::class, 'update'])->whereNumber('location')->name('update');
        Route::delete('/{location}', [LocationController::class, 'destroy'])->whereNumber('location')->name('destroy');
    });
    Route::prefix('admin/permissions/ga')->name('permissions.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:it'])->group(function (): void {
        Route::get('/', [RolePermissionController::class, 'show'])->name('show');
        Route::put('/', [RolePermissionController::class, 'update'])->middleware('throttle:20,1')->name('update');
    });
    Route::prefix('master/accounts')->name('accounts.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('/', [AdminAccountController::class, 'index'])->name('index');
        Route::post('/', [AdminAccountController::class, 'store'])->name('store');
        Route::get('/{account}', [AdminAccountController::class, 'show'])->whereNumber('account')->name('show');
        Route::put('/{account}', [AdminAccountController::class, 'update'])->whereNumber('account')->name('update');
        Route::delete('/{account}', [AdminAccountController::class, 'destroy'])->whereNumber('account')->name('destroy');
    });
    Route::get('admin/services', ActiveWorkSessionController::class)
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->name('admin.services.index');
    Route::prefix('admin/attendance')->name('admin.attendance.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function () use ($retiredAttendance): void {
        Route::get('drivers', [AdminAttendanceController::class, 'options'])->name('drivers');
        Route::get('options/{type}', [AdminAttendanceController::class, 'options'])->whereIn('type', ['vehicles', 'locations'])->name('options');
        Route::get('/', [AdminAttendanceController::class, 'index'])->name('index');
        Route::get('{attendance}', AdminAttendanceDetailController::class)->whereNumber('attendance')->name('show');
        Route::post('{attendance}/reviews', $retiredAttendance)->whereNumber('attendance')->middleware('throttle:30,1')->name('reviews.store');
        Route::post('{attendance}/corrections', [AdminAttendanceCorrectionController::class, 'store'])->whereNumber('attendance')->middleware('throttle:30,1')->name('corrections.store');
        Route::post('{attendance}/early-review', $retiredAttendance)->whereNumber('attendance')->middleware('throttle:30,1')->name('early-review.store');
        Route::post('{attendance}/boarding-exception', $retiredAttendance)->whereNumber('attendance')->middleware('throttle:30,1')->name('boarding-exception.store');
    });
    Route::get('admin/overview', AdminOverviewController::class)
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->name('admin.overview');
    Route::prefix('admin/audit')->name('admin.audit.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
        Route::get('/', [AdminAuditLogController::class, 'index'])->name('index');
        Route::get('emails', [AdminAuditLogController::class, 'emails'])->name('emails');
        Route::get('{audit}', [AdminAuditLogController::class, 'show'])->whereNumber('audit')->name('show');
    });
    Route::get('admin/reports/attendance/{period}', AdminAttendanceReportController::class)
        ->whereIn('period', ['daily', 'monthly'])
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->name('admin.reports.attendance');
    Route::get('admin/reports/attendance/{period}/export', [AdminAttendanceReportController::class, 'export'])
        ->whereIn('period', ['daily', 'monthly'])
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it', 'throttle:10,1'])->name('admin.reports.attendance.export');
    Route::get('admin/reports/attendance/detail/{attendance}', [AdminAttendanceReportController::class, 'show'])
        ->whereNumber('attendance')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->name('admin.reports.attendance.show');
    Route::prefix('admin/reports/attendance/monthly/drivers')->name('admin.reports.attendance.monthly.')
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:ga,it'])->group(function (): void {
            Route::get('{driver}', [AdminAttendanceReportController::class, 'monthlyDriver'])->whereNumber('driver')->name('driver');
            Route::get('{driver}/export', [AdminAttendanceReportController::class, 'monthlyDriverExport'])
                ->whereNumber('driver')->middleware('throttle:10,1')->name('driver.export');
            Route::get('{driver}/sessions/{attendance}', [AdminAttendanceReportController::class, 'monthlySession'])
                ->whereNumber(['driver', 'attendance'])->name('session');
        });
    Route::prefix('admin/security/clock-out')->name('admin.security.clock-out.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', EnsureAttendanceActor::class, 'role:security'])->group(function (): void {
        Route::get('/', [SecurityClockOutController::class, 'show'])->name('show');
        Route::post('/', [SecurityClockOutController::class, 'store'])->middleware('throttle:30,1')->name('store');
    });
    Route::get('status', ApiStatusController::class)->name('status');
    Route::prefix('portal')->name('portal.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', EnsureAttendanceActor::class, 'role:driver'])->group(function (): void {
        Route::get('clock-in', [ClockInController::class, 'show'])->name('clock-in.show');
        Route::post('clock-in', [ClockInController::class, 'store'])->middleware('throttle:30,1')->name('clock-in.store');
        Route::post('location-check', [ClockInController::class, 'checkLocation'])->middleware('throttle:30,1')->name('location-check');
        Route::get('drive-in-return', [ReturnDriveInController::class, 'show'])->name('drive-in-return.show');
        Route::post('drive-in-return', [ReturnDriveInController::class, 'store'])->middleware('throttle:30,1')->name('drive-in-return.store');
        Route::patch('drive-in-return', [ReturnDriveInController::class, 'update'])->middleware('throttle:30,1')->name('drive-in-return.update');
    });
    Route::prefix('portal/mess-clock-out')->name('portal.mess-clock-out.')->middleware(['web', 'auth:web', 'account.active', 'auth.session', EnsureAttendanceActor::class, 'role:user'])->group(function (): void {
        Route::get('/', [MessClockOutController::class, 'show'])->name('show');
        Route::post('location-check', [MessClockOutController::class, 'checkLocation'])->middleware('throttle:30,1')->name('location-check');
        Route::post('/', [MessClockOutController::class, 'store'])->middleware('throttle:30,1')->name('store');
    });
    Route::get('portal/history', [AttendanceHistoryController::class, 'index'])
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:driver,user'])->name('portal.history');
    Route::get('admin/security/history', [AttendanceHistoryController::class, 'index'])
        ->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:security'])->name('admin.security.history');
    Route::any('portal/{legacy}', $retiredAttendance)
        ->where('legacy', '.*')->middleware(['web', 'auth:web', 'account.active', 'auth.session', 'role:driver,user']);
    Route::any('attendance/{legacy?}', $retiredAttendance)
        ->where('legacy', '.*')->middleware(['web', 'auth:web', 'account.active', 'auth.session']);
    Route::prefix('auth')->name('auth.')->middleware('web')->group(function (): void {
        Route::get('csrf-cookie', [AuthSessionController::class, 'csrf'])->name('csrf');
        Route::post('login', [AuthSessionController::class, 'store'])->middleware('throttle:drivehub-login')->name('login');
        Route::post('logout', [AuthSessionController::class, 'destroy'])->name('logout');
        Route::middleware(['auth:web', 'account.active', 'auth.session'])->group(function (): void {
            Route::get('me', [AuthSessionController::class, 'show'])->name('me');
            Route::get('profile', AccountProfileController::class)->name('profile');
            Route::patch('password', PasswordController::class)->middleware('throttle:drivehub-password')->name('password');
        });
    });
});

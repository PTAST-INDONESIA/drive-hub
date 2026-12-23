<x-admin.layout :role="$role" :section="$section" :page="$page" :navigation="$navigation" :profile="$profile" :date="$date">
    @if ($section === 'overview' && $role === 'security')
        @include('admin.security-clock-out')
    @elseif ($section === 'history' && $role === 'security')
        @include('admin.security-history')
    @elseif ($section === 'overview')
        @include('admin.overview')
    @elseif (in_array($section, ['reports', 'reports-monthly'], true))
        @if (isset($reportDetailId))
            @include('admin.attendance-report-detail')
        @elseif (isset($monthlyReportDriver))
            @include('admin.attendance-report-monthly-detail')
        @else
            @include('admin.attendance-report')
        @endif
    @elseif ($section === 'services')
        @include('admin.active-work-sessions')
    @elseif ($section === 'attendance')
        @isset($attendanceDetailId)
            @include('admin.attendance-detail')
        @else
            @include('admin.attendance')
        @endisset
    @elseif ($section === 'accounts')
        @include('admin.accounts')
    @elseif ($section === 'access')
        @include('admin.permissions')
    @elseif ($section === 'audit-emails')
        @include('admin.audit-emails')
    @elseif (in_array($section, ['audit', 'audit-access', 'audit-attendance', 'audit-master', 'audit-reports'], true))
        @include('admin.audit-log')
    @elseif ($section === 'vehicles')
        @include('admin.vehicles')
    @elseif ($section === 'locations')
        @isset($locationEditor)
            @include('admin.location-editor')
        @else
            @include('admin.locations')
        @endisset
    @elseif ($section === 'users')
        @include('admin.passengers')
    @elseif ($section === 'drivers')
        @include('admin.drivers')
    @elseif ($section === 'settings')
        @include('admin.smtp-settings')
    @elseif ($section === 'database')
        @include('admin.database-settings')
    @elseif ($section === 'report-schedules')
        @include('admin.report-schedules')
    @else
        @include('admin.account')
    @endif
</x-admin.layout>

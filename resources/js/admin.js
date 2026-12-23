import '../css/admin.css';
import jqueryUrl from '../views/template/full-version/assets/vendor/libs/jquery/jquery.js?url';
import popperUrl from '../views/template/full-version/assets/vendor/libs/popper/popper.js?url';
import bootstrapUrl from '../views/template/full-version/assets/vendor/js/bootstrap.js?url';
import notyfUrl from '../views/template/full-version/assets/vendor/libs/notyf/notyf.js?url';
import wavesUrl from '../views/template/full-version/assets/vendor/libs/node-waves/node-waves.js?url';
import scrollbarUrl from '../views/template/full-version/assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js?url';
import hammerUrl from '../views/template/full-version/assets/vendor/libs/hammer/hammer.js?url';
import helpersUrl from '../views/template/full-version/assets/vendor/js/helpers.js?url';
import menuUrl from '../views/template/full-version/assets/vendor/js/menu.js?url';
import dataTablesUrl from '../views/template/full-version/assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js?url';
import apexChartsUrl from '../views/template/full-version/assets/vendor/libs/apex-charts/apexcharts.js?url';
import leafletUrl from '../views/template/full-version/assets/vendor/libs/leaflet/leaflet.js?url';
import select2Url from '../views/template/full-version/assets/vendor/libs/select2/select2.js?url';
import configUrl from '../views/template/full-version/assets/js/config.js?url';
import autocompleteUrl from '../views/template/full-version/assets/vendor/libs/@algolia/autocomplete-js.js?url';
import { initializeTemplateSearch } from './admin-search';

window.addEventListener('drivehub:session-ended', () => {
    window.location.replace('/login?expired=1');
});

function loadScript(url) {
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.onload = resolve;
        script.onerror = () => reject(new Error('Unable to load a Vuexy asset.'));
        document.head.append(script);
    });
}

let leafletLoading;
function loadLeaflet() {
    if (window.L) return Promise.resolve();
    leafletLoading ??= loadScript(leafletUrl).catch((error) => {
        leafletLoading = undefined;
        throw error;
    });
    return leafletLoading;
}

async function initializeWorkspace() {
    const themeKey = 'templateCustomizer-ast-drivehub-admin--Theme';
    let selectedTheme = 'light';
    try {
        selectedTheme =
            localStorage.getItem(themeKey) ||
            localStorage.getItem('ast-drivehub-admin:theme') ||
            'light';
    } catch {
        // The default theme does not require storage.
    }
    if (!['light', 'dark', 'system'].includes(selectedTheme)) selectedTheme = 'light';
    const dark =
        selectedTheme === 'dark' ||
        (selectedTheme === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
    for (const url of [
        helpersUrl,
        jqueryUrl,
        popperUrl,
        bootstrapUrl,
        notyfUrl,
        wavesUrl,
        scrollbarUrl,
        hammerUrl,
        menuUrl,
    ]) {
        await loadScript(url);
    }

    const Helpers = window.Helpers;
    const root = document.documentElement;
    // Vuexy main.js uses this value to compensate its fixed navbar when body scrolling is locked.
    function getScrollbarWidth() {
        if (
            document.body.classList.contains('modal-open') ||
            document.body.classList.contains('admin-search-open')
        )
            return;
        const scrollbarWidth = window.innerWidth - document.documentElement.clientWidth;
        document.body.style.setProperty('--bs-scrollbar-width', `${scrollbarWidth}px`);
    }
    getScrollbarWidth();
    document.addEventListener('show.bs.modal', getScrollbarWidth);
    document.addEventListener('hidden.bs.modal', getScrollbarWidth);
    document.addEventListener('drivehub:search-opening', getScrollbarWidth);
    document.addEventListener('show.bs.modal', (event) => {
        if (!event.target.matches('.dtr-bs-modal')) return;
        event.target.querySelector('.modal-dialog')?.classList.add('modal-dialog-centered');
        event.target.querySelector('.btn-close')?.setAttribute('aria-label', 'Tutup');
    });
    window.addEventListener('resize', getScrollbarWidth);
    window.templateName = root.dataset.template;
    await loadScript(configUrl);
    window.isRtl = Helpers.isRtl();
    window.isDarkStyle = Helpers.isDarkStyle();

    Helpers.mainMenu = new window.Menu(document.getElementById('layout-menu'), {
        orientation: 'vertical',
        closeChildren: false,
        showDropdownOnHover: true,
        onOpened: syncMenuState,
        onClosed: syncMenuState,
    });
    Helpers.setAutoUpdate(true);

    const preference = 'templateCustomizer-ast-drivehub-admin--LayoutCollapsed';
    try {
        const saved = localStorage.getItem(preference);
        if (!Helpers.isSmallScreen() && saved !== null) {
            Helpers.setCollapsed(saved === 'true', false);
        }
    } catch {
        // The template remains usable without browser storage.
    }

    function syncMenuState() {
        document.querySelectorAll('[data-sidebar-toggle]').forEach((toggle) => {
            const expanded = !Helpers.isCollapsed();
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.setAttribute('aria-label', expanded ? 'Perkecil menu' : 'Perluas menu');
        });
        document.querySelectorAll('.menu-toggle').forEach((toggle) => {
            toggle.setAttribute(
                'aria-expanded',
                String(toggle.closest('.menu-item').classList.contains('open')),
            );
        });
    }

    document.querySelectorAll('.layout-menu-toggle').forEach((toggle) => {
        toggle.addEventListener('click', (event) => {
            event.preventDefault();
            Helpers.toggleCollapsed();
            if (!Helpers.isSmallScreen()) {
                try {
                    localStorage.setItem(preference, String(Helpers.isCollapsed()));
                } catch {
                    // Persistence is optional.
                }
            }
            syncMenuState();
        });
    });
    Helpers.scrollToActive(false);
    Helpers.swipeIn('.drag-target', () => {
        Helpers.setCollapsed(false);
        syncMenuState();
    });
    Helpers.swipeOut('#layout-menu', () => {
        if (Helpers.isSmallScreen()) {
            Helpers.setCollapsed(true);
            syncMenuState();
        }
    });
    window.addEventListener('resize', syncMenuState);
    syncMenuState();

    window.Waves.init();
    window.Waves.attach(
        ".btn[class*='btn-']:not(.position-relative):not([class*='btn-outline-']):not([class*='btn-label-']):not([class*='btn-text-'])",
        ['waves-light'],
    );
    window.Waves.attach(
        "[class*='btn-outline-']:not(.position-relative), [class*='btn-label-']:not(.position-relative), [class*='btn-text-']:not(.position-relative)",
    );
    window.Waves.attach(
        '.pagination:not([class*="pagination-outline-"]) .page-item.active .page-link',
        ['waves-light'],
    );
    window.Waves.attach('.pagination .page-item .page-link');
    window.Waves.attach('.dropdown-menu .dropdown-item');
    window.Waves.attach('[data-bs-theme="light"] .list-group .list-group-item-action');
    window.Waves.attach('[data-bs-theme="dark"] .list-group .list-group-item-action', [
        'waves-light',
    ]);
    window.Waves.attach('.nav-tabs:not(.nav-tabs-widget) .nav-item .nav-link');
    window.Waves.attach('.nav-pills .nav-item .nav-link', ['waves-light']);
    Helpers.initNavbarDropdownScrollbar();
    Helpers.initCustomOptionCheck();
    Helpers.initSidebarToggle();
    document
        .querySelectorAll('[data-bs-toggle="tooltip"]')
        .forEach((element) => bootstrap.Tooltip.getOrCreateInstance(element));
    document
        .querySelectorAll('[data-bs-toggle="popover"]')
        .forEach((element) => bootstrap.Popover.getOrCreateInstance(element));
    document.querySelectorAll('.accordion').forEach((element) => {
        element.addEventListener('show.bs.collapse', (event) =>
            event.target.closest('.accordion-item')?.classList.add('active'),
        );
        element.addEventListener('hide.bs.collapse', (event) =>
            event.target.closest('.accordion-item')?.classList.remove('active'),
        );
    });
    const menuInner = document.querySelector('.menu-inner');
    const menuShadow = document.querySelector('.menu-inner-shadow');
    menuInner?.addEventListener('ps-scroll-y', () => {
        if (menuShadow)
            menuShadow.style.display = menuInner.querySelector('.ps__thumb-y')?.offsetTop
                ? 'block'
                : 'none';
    });

    function syncTemplateConfig() {
        const config = window.config;
        if (!config) return;
        config.colors = {
            primary: Helpers.getCssVar('primary'),
            secondary: Helpers.getCssVar('secondary'),
            success: Helpers.getCssVar('success'),
            info: Helpers.getCssVar('info'),
            warning: Helpers.getCssVar('warning'),
            danger: Helpers.getCssVar('danger'),
            dark: Helpers.getCssVar('dark'),
            black: Helpers.getCssVar('pure-black'),
            white: Helpers.getCssVar('white'),
            cardColor: Helpers.getCssVar('paper-bg'),
            bodyBg: Helpers.getCssVar('body-bg'),
            bodyColor: Helpers.getCssVar('body-color'),
            headingColor: Helpers.getCssVar('heading-color'),
            textMuted: Helpers.getCssVar('secondary-color'),
            borderColor: Helpers.getCssVar('border-color'),
        };
        config.colors_label = {
            primary: Helpers.getCssVar('primary-bg-subtle'),
            secondary: Helpers.getCssVar('secondary-bg-subtle'),
            success: Helpers.getCssVar('success-bg-subtle'),
            info: Helpers.getCssVar('info-bg-subtle'),
            warning: Helpers.getCssVar('warning-bg-subtle'),
            danger: Helpers.getCssVar('danger-bg-subtle'),
            dark: Helpers.getCssVar('dark-bg-subtle'),
        };
        config.fontFamily = Helpers.getCssVar('font-family-base');
    }

    function applyThemeChange(theme, focus = false) {
        Helpers.setTheme(theme);
        if (focus) {
            Helpers.showActiveTheme(theme, true);
        }
        Helpers.switchImage(root.dataset.bsTheme);
        window.isDarkStyle = Helpers.isDarkStyle();
        syncTemplateConfig();
        document.dispatchEvent(
            new CustomEvent('drivehub:theme-changed', {
                detail: { theme: root.dataset.bsTheme, preference: theme },
            }),
        );
    }

    Helpers.showActiveTheme(selectedTheme);
    document.querySelectorAll('[data-bs-theme-value]').forEach((button) => {
        const active = button.dataset.bsThemeValue === selectedTheme;
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', String(active));
        button.addEventListener('click', () => {
            selectedTheme = button.dataset.bsThemeValue;
            try {
                Helpers.setStoredTheme(root.dataset.template, selectedTheme);
            } catch {
                // The active page remains usable without browser storage.
            }
            applyThemeChange(selectedTheme, true);
        });
    });
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (selectedTheme !== 'system') return;
        applyThemeChange('system');
    });
    await loadScript(autocompleteUrl);
    initializeTemplateSearch();
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && Helpers.isSmallScreen()) {
            Helpers.setCollapsed(true);
            syncMenuState();
        }
    });
    document.querySelectorAll('[data-bs-target="#admin-profile"]').forEach((button) => {
        button.addEventListener('click', () => {
            window.bootstrap.Dropdown.getInstance(
                document.querySelector('.dropdown-user > [data-bs-toggle="dropdown"]'),
            )?.hide();
        });
    });
    if (
        document.querySelector(
            '.dt-route-vehicles, .datatables-users, .datatables-vehicles, .datatables-drivers, .datatables-locations, .datatables-passengers, .datatables-attendance, #admin-attendance-report, #admin-attendance-report-monthly-detail, #security-history, #active-work-sessions, #admin-audit-log, #admin-audit-emails, #admin-report-schedules',
        )
    ) {
        await loadScript(dataTablesUrl);
    }
    if (document.getElementById('admin-summary')) {
        const { initializeOverview } = await import('./admin-overview.js');
        await initializeOverview(() => window.ApexCharts || loadScript(apexChartsUrl));
    }
    if (document.getElementById('admin-password-form')) {
        const { initializeAccount } = await import('./admin-account.js');
        initializeAccount();
    }
    if (document.getElementById('security-clock-out')) {
        const { initializeSecurityClockOut } = await import('./admin-security-clock-out.js');
        await initializeSecurityClockOut();
    }
    if (document.getElementById('admin-smtp-settings')) {
        const { initializeSmtpSettings } = await import('./admin-smtp-settings.js');
        await initializeSmtpSettings();
    }
    if (document.getElementById('admin-database-settings')) {
        const { initializeDatabaseSettings } = await import('./admin-database-settings.js');
        await initializeDatabaseSettings();
    }
    if (document.getElementById('admin-report-schedules')) {
        const { initializeReportSchedules } = await import('./admin-report-schedules.js');
        await initializeReportSchedules();
    }
    if (document.getElementById('admin-accounts')) {
        const { initializeAccounts } = await import('./admin-accounts.js');
        await initializeAccounts();
    }
    if (document.getElementById('admin-permissions')) {
        const { initializePermissions } = await import('./admin-permissions.js');
        await initializePermissions();
    }
    if (document.getElementById('admin-audit-log')) {
        const { initializeAuditLog } = await import('./admin-audit-log.js');
        initializeAuditLog();
    }
    if (document.getElementById('admin-audit-emails')) {
        const { initializeAuditEmails } = await import('./admin-audit-emails.js');
        initializeAuditEmails();
    }
    if (document.getElementById('admin-vehicles')) {
        const { initializeVehicles } = await import('./admin-vehicles.js');
        await initializeVehicles();
    }
    if (document.getElementById('admin-attendance-detail')) {
        const { initializeAttendanceDetail } = await import('./admin-attendance-detail.js');
        await initializeAttendanceDetail(loadLeaflet);
    }
    if (document.getElementById('security-history')) {
        const { initializeSecurityHistory } = await import('./admin-security-history.js');
        initializeSecurityHistory();
    }
    if (document.getElementById('active-work-sessions')) {
        const { initializeActiveWorkSessions } = await import('./admin-active-work-sessions.js');
        initializeActiveWorkSessions();
    }
    if (document.getElementById('admin-attendance')) {
        await loadScript(select2Url);
        const { initializeAttendance } = await import('./admin-attendance.js');
        await initializeAttendance();
    }
    if (document.getElementById('admin-attendance-report')) {
        const { initializeAttendanceReport } = await import('./admin-attendance-report.js');
        initializeAttendanceReport();
    }
    if (document.getElementById('admin-attendance-report-monthly-detail')) {
        const { initializeMonthlyReportDetail } = await import('./admin-attendance-report.js');
        initializeMonthlyReportDetail();
    }
    if (document.getElementById('admin-attendance-report-detail')) {
        const { initializeAttendanceReportDetail } = await import('./admin-attendance-report.js');
        await initializeAttendanceReportDetail(loadLeaflet);
    }
    if (document.getElementById('admin-drivers')) {
        await loadScript(select2Url);
        const { initializeDrivers } = await import('./admin-drivers.js');
        await initializeDrivers();
    }
    if (document.getElementById('admin-locations')) {
        const { initializeLocations } = await import('./admin-locations.js');
        await initializeLocations();
    }
    if (document.getElementById('admin-location-editor')) {
        await loadLeaflet();
        const { initializeLocationEditor } = await import('./admin-location-editor.js');
        await initializeLocationEditor();
    }
    if (document.getElementById('admin-passengers')) {
        await loadScript(select2Url);
        const { initializePassengers } = await import('./admin-passengers.js');
        await initializePassengers();
    }
    root.dataset.adminReady = 'true';
}

initializeWorkspace().catch((error) => {
    document.getElementById('admin-load-error').hidden = false;
    console.error(error);
});

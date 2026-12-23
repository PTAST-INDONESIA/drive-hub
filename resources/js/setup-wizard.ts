import '../css/setup-wizard.css';
import { apiErrors, apiMessage, http } from './services/http';

type DriverName = 'sqlite' | 'sqlsrv';
type StepId = 1 | 2 | 3 | 4 | 'done';

interface ServerRequirements {
    php_version: string;
    php_ok: boolean;
    app_key_set: boolean;
    storage_writable: boolean;
    drivers: {
        sqlite: { available: boolean; label: string };
        sqlsrv: { available: boolean; label: string };
    };
    extensions: {
        openssl: boolean;
        zip: boolean;
        mbstring: boolean;
    };
    ready: boolean;
}

interface DatabaseSummary {
    source: 'runtime' | 'env';
    driver: string;
    database: string | null;
    host: string | null;
    port: string | null;
    username: string | null;
    has_password: boolean;
    encrypt: boolean | null;
    trust_server_certificate: boolean | null;
    login_timeout: number | null;
    foreign_key_constraints: boolean | null;
}

interface SmtpSummary {
    host: string | null;
    port: number;
    encryption: string;
    username: string | null;
    from_address: string | null;
    from_name: string | null;
    has_password: boolean;
}

interface SetupStatusPayload {
    installed: boolean;
    reopen_mode: boolean;
    back_url: string | null;
    requirements: ServerRequirements;
    default_sqlite_path: string;
    database_configured: boolean;
    database_ready: boolean;
    database: DatabaseSummary | null;
    smtp_configured: boolean;
    smtp: SmtpSummary | null;
    admin: { nik: string; name: string } | null;
}

function csrfHeaders(): Record<string, string> {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    return token ? { 'X-CSRF-TOKEN': token } : {};
}

function setHidden(el: HTMLElement | null, hidden: boolean): void {
    if (!el) return;
    el.hidden = hidden;
    el.classList.toggle('d-none', hidden);
}

function showAlert(
    el: HTMLElement | null,
    tone: 'success' | 'danger' | 'info' | 'warning' | null,
    message = '',
): void {
    if (!el) return;
    el.classList.remove('alert-success', 'alert-danger', 'alert-info', 'alert-warning');
    if (!tone || !message) {
        el.textContent = '';
        setHidden(el, true);
        return;
    }
    el.classList.add(`alert-${tone}`);
    el.textContent = message;
    setHidden(el, false);
}

function setButtonBusy(button: HTMLButtonElement | null, busy: boolean, busyLabel: string): void {
    if (!button) return;
    const label = button.querySelector('span');
    if (busy) {
        if (!button.dataset.idleLabel && label) {
            button.dataset.idleLabel = label.textContent ?? '';
        }
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        if (label) label.textContent = busyLabel;
    } else {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        if (label && button.dataset.idleLabel !== undefined) {
            label.textContent = button.dataset.idleLabel;
        }
    }
}

function clearFieldErrors(container: ParentNode, attrPrefix: string): void {
    container.querySelectorAll<HTMLElement>(`[data-${attrPrefix}-field-error]`).forEach((el) => {
        el.textContent = '';
        el.style.display = '';
    });
    container.querySelectorAll<HTMLElement>('.is-invalid').forEach((el) => {
        el.classList.remove('is-invalid');
    });
}

function applyFieldErrors(
    container: ParentNode,
    attrPrefix: string,
    errors: Record<string, string[]>,
    fieldInputMap?: Record<string, string>,
): void {
    clearFieldErrors(container, attrPrefix);
    let firstInvalid: HTMLElement | null = null;

    for (const [field, messages] of Object.entries(errors)) {
        const message = messages[0];
        if (!message) continue;

        const targetName = fieldInputMap?.[field] ?? field;
        const input = container.querySelector<HTMLElement>(`[name="${targetName}"]`);
        if (input) {
            input.classList.add('is-invalid');
            firstInvalid ??= input;
        }

        const errorBox = container.querySelector<HTMLElement>(
            `[data-${attrPrefix}-field-error="${field}"]`,
        );
        if (errorBox) {
            errorBox.textContent = message;
            errorBox.style.display = 'block';
        }
    }

    firstInvalid?.focus();
}

function buildRequirementItem(
    label: string,
    detail: string,
    ok: boolean,
    optional = false,
): HTMLLIElement {
    const li = document.createElement('li');
    li.className = 'list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2 py-3';

    const left = document.createElement('div');
    left.className = 'd-flex align-items-center gap-3';

    const icon = document.createElement('i');
    icon.setAttribute('aria-hidden', 'true');
    icon.className = ok
        ? 'icon-base ti tabler-circle-check text-success icon-md'
        : optional
          ? 'icon-base ti tabler-info-circle text-warning icon-md'
          : 'icon-base ti tabler-circle-x text-danger icon-md';

    const copy = document.createElement('div');
    const title = document.createElement('div');
    title.className = 'fw-medium text-heading';
    title.textContent = label;
    const sub = document.createElement('small');
    sub.className = 'text-body-secondary';
    sub.textContent = detail;

    copy.append(title, sub);
    left.append(icon, copy);

    const badge = document.createElement('span');
    badge.className = ok
        ? 'badge bg-label-success'
        : optional
          ? 'badge bg-label-warning'
          : 'badge bg-label-danger';
    badge.textContent = ok ? 'Siap' : optional ? 'Opsional' : 'Perlu perbaikan';

    li.append(left, badge);
    return li;
}

function initPasswordToggles(root: HTMLElement): void {
    root.querySelectorAll<HTMLButtonElement>('[data-password-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.dataset.passwordToggle;
            if (!targetId) return;
            const input = document.getElementById(targetId) as HTMLInputElement | null;
            if (!input) return;

            const showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            btn.setAttribute('aria-pressed', showing ? 'false' : 'true');

            const icon = btn.querySelector('i');
            if (icon) {
                icon.classList.toggle('tabler-eye-off', showing);
                icon.classList.toggle('tabler-eye', !showing);
            }
        });
    });
}

function initSetupWizard(): void {
    const root = document.getElementById('setup-wizard-root');
    if (!root) return;

    const statusUrl = root.dataset.statusUrl ?? '/api/v1/setup/status';
    const dbTestUrl = root.dataset.dbTestUrl ?? '/api/v1/setup/database/test';
    const dbConfigureUrl = root.dataset.dbConfigureUrl ?? '/api/v1/setup/database/configure';
    const smtpTestUrl = root.dataset.smtpTestUrl ?? '/api/v1/setup/smtp/test';
    const smtpSaveUrl = root.dataset.smtpSaveUrl ?? '/api/v1/setup/smtp';
    const completeUrl = root.dataset.completeUrl ?? '/api/v1/setup/complete';
    const closeUrl = root.dataset.closeUrl ?? '/api/v1/setup/close';

    const brandWrap = root.querySelector<HTMLElement>('[data-setup-brand]');
    const backBtn = root.querySelector<HTMLButtonElement>('[data-setup-back]');
    const dbSkipBtn = root.querySelector<HTMLButtonElement>('[data-db-skip]');
    const adminAutoLoginWrap = root.querySelector<HTMLElement>('[data-admin-autologin-wrap]');

    const reqLoading = root.querySelector<HTMLElement>('[data-req-loading]');
    const reqError = root.querySelector<HTMLElement>('[data-req-error]');
    const reqErrorMessage = root.querySelector<HTMLElement>('[data-req-error-message]');
    const reqContent = root.querySelector<HTMLElement>('[data-req-content]');
    const reqList = root.querySelector<HTMLUListElement>('[data-req-list]');
    const reqWarning = root.querySelector<HTMLElement>('[data-req-warning]');
    const reqNextBtn = root.querySelector<HTMLButtonElement>('[data-step-next="2"]');

    const dbForm = root.querySelector<HTMLFormElement>('[data-db-form]');
    const dbAlert = root.querySelector<HTMLElement>('[data-db-alert]');
    const dbTestBtn = root.querySelector<HTMLButtonElement>('[data-db-test]');
    const dbSubmitBtn = root.querySelector<HTMLButtonElement>('[data-db-submit]');
    const sqliteInput = root.querySelector<HTMLInputElement>('#setup-sqlite-path');

    const smtpForm = root.querySelector<HTMLFormElement>('[data-smtp-form]');
    const smtpAlert = root.querySelector<HTMLElement>('[data-smtp-alert]');
    const smtpEncryption = root.querySelector<HTMLSelectElement>('#setup-smtp-encryption');
    const smtpCredentials = root.querySelector<HTMLElement>('[data-smtp-credentials]');
    const smtpSkipBtn = root.querySelector<HTMLButtonElement>('[data-smtp-skip]');
    const smtpTestBtn = root.querySelector<HTMLButtonElement>('[data-smtp-test]');
    const smtpSubmitBtn = root.querySelector<HTMLButtonElement>('[data-smtp-submit]');

    const adminForm = root.querySelector<HTMLFormElement>('[data-admin-form]');
    const adminAlert = root.querySelector<HTMLElement>('[data-admin-alert]');
    const adminSubmitBtn = root.querySelector<HTMLButtonElement>('[data-admin-submit]');

    const stepperEl = root.querySelector<HTMLElement>('[data-setup-stepper]');
    let currentStep: StepId = 1;
    let selectedDriver: DriverName = 'sqlite';
    let availableDrivers: Record<DriverName, boolean> = { sqlite: true, sqlsrv: false };
    let configuredDbEngine = 'SQLite';
    let configuredDbDetail = 'drivehub.sqlite';
    let configuredDbTitle = '';
    let configuredSmtpStatus = 'Belum diatur';
    let configuredSmtpDetail = 'Dapat diatur di menu IT';
    let reopenMode = false;
    let savedDbHasPassword = false;
    let savedDbSource: 'runtime' | 'env' | null = null;
    let savedDbDriver: string | null = null;
    let busy = false;

    function applyDatabaseSummary(db: DatabaseSummary): void {
        if (db.driver === 'sqlsrv') {
            configuredDbEngine = 'SQL Server';
            const hostPart = db.host ? (db.port ? `${db.host}:${db.port}` : db.host) : '';
            const dbName = db.database ?? '';
            configuredDbDetail = [hostPart, dbName].filter(Boolean).join(' · ') || 'SQL Server';
            configuredDbTitle = configuredDbDetail;
            return;
        }

        configuredDbEngine = 'SQLite';
        const fullPath = db.database ?? '';
        const baseName = fullPath.split(/[\\/]/).filter(Boolean).pop() ?? 'drivehub.sqlite';
        configuredDbDetail = baseName;
        configuredDbTitle = fullPath || baseName;
    }

    function applySmtpSummary(host: string | null, port?: number | string | null): void {
        const cleanHost = (host ?? '').trim();
        if (!cleanHost) {
            configuredSmtpStatus = 'Belum diatur';
            configuredSmtpDetail = 'Dapat diatur di menu IT';
            return;
        }
        configuredSmtpStatus = 'Terkonfigurasi';
        configuredSmtpDetail = port ? `${cleanHost}:${port}` : cleanHost;
    }

    initPasswordToggles(root);

    function goToStep(step: StepId): void {
        currentStep = step;
        const numericStep = step === 'done' ? 5 : step;
        stepperEl?.classList.toggle('is-complete', step === 'done');

        root?.querySelectorAll<HTMLElement>('[data-step-indicator]').forEach((el) => {
            const index = Number(el.dataset.stepIndicator);
            const isActive = step !== 'done' && index === step;
            const isCrossed = index < numericStep;
            el.classList.toggle('active', isActive);
            el.classList.toggle('crossed', isCrossed);
            const trigger = el.querySelector<HTMLButtonElement>('.step-trigger');
            trigger?.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        root?.querySelectorAll<HTMLElement>('[data-step-panel]').forEach((panel) => {
            const active = panel.dataset.stepPanel === String(step);
            panel.classList.toggle('active', active);
        });

        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function selectDriver(driver: DriverName): void {
        selectedDriver = driver;
        root?.querySelectorAll<HTMLElement>('[data-driver-card]').forEach((card) => {
            const cardDriver = card.dataset.driverCard as DriverName;
            const radio = card.querySelector<HTMLInputElement>('input[type="radio"]');
            const selected = cardDriver === driver;
            card.classList.toggle('is-selected', selected);
            if (radio) radio.checked = selected;
        });

        setHidden(root?.querySelector<HTMLElement>('[data-db-section="sqlite"]') ?? null, driver !== 'sqlite');
        setHidden(root?.querySelector<HTMLElement>('[data-db-section="sqlsrv"]') ?? null, driver !== 'sqlsrv');
        if (dbForm) clearFieldErrors(dbForm, 'db');
        showAlert(dbAlert, null);
    }

    function syncSmtpCredentialsVisibility(): void {
        const isNone = smtpEncryption?.value === 'none';
        setHidden(smtpCredentials, isNone);
        smtpCredentials?.querySelectorAll<HTMLInputElement>('input').forEach((input) => {
            input.disabled = isNone;
        });
    }

    function readDatabasePayload(): Record<string, unknown> {
        if (selectedDriver === 'sqlite') {
            return {
                driver: 'sqlite',
                database: sqliteInput?.value.trim() || null,
                foreign_key_constraints: true,
            };
        }

        const host = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-host')?.value.trim() ?? '';
        const portRaw = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-port')?.value.trim() ?? '';
        const database = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-database')?.value.trim() ?? '';
        const timeoutRaw = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-timeout')?.value.trim() ?? '15';
        const username = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-username')?.value.trim() ?? '';
        const password = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-password')?.value ?? '';
        const encrypt = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-encrypt')?.checked ?? true;
        const trust = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-trust')?.checked ?? false;
        const keepExistingPassword =
            password === '' && savedDbSource === 'runtime' && savedDbDriver === 'sqlsrv' && savedDbHasPassword;

        return {
            driver: 'sqlsrv',
            host,
            port: portRaw === '' ? null : Number(portRaw),
            database,
            username: username === '' ? null : username,
            password: password === '' ? null : password,
            keep_existing_password: keepExistingPassword,
            encrypt,
            trust_server_certificate: trust,
            login_timeout: timeoutRaw === '' ? 15 : Number(timeoutRaw),
        };
    }

    function readSmtpPayload(): Record<string, unknown> {
        const encryption = smtpEncryption?.value ?? 'starttls';
        const host = root?.querySelector<HTMLInputElement>('#setup-smtp-host')?.value.trim() ?? '';
        const portRaw = root?.querySelector<HTMLInputElement>('#setup-smtp-port')?.value.trim() ?? '587';
        const username = root?.querySelector<HTMLInputElement>('#setup-smtp-username')?.value.trim() ?? '';
        const password = root?.querySelector<HTMLInputElement>('#setup-smtp-password')?.value ?? '';
        const fromAddress = root?.querySelector<HTMLInputElement>('#setup-smtp-from-address')?.value.trim() ?? '';
        const fromName = root?.querySelector<HTMLInputElement>('#setup-smtp-from-name')?.value.trim() ?? '';

        return {
            host,
            port: portRaw === '' ? null : Number(portRaw),
            encryption,
            username: encryption === 'none' || username === '' ? null : username,
            password: encryption === 'none' || password === '' ? null : password,
            from_address: fromAddress === '' ? null : fromAddress,
            from_name: fromName === '' ? null : fromName,
        };
    }

    async function ensureCsrfCookie(): Promise<void> {
        await http.get('/auth/csrf-cookie');
    }

    async function loadStatus(): Promise<void> {
        setHidden(reqLoading, false);
        setHidden(reqError, true);
        setHidden(reqContent, true);

        try {
            const response = await http.get<{ data: SetupStatusPayload }>(statusUrl);
            const data = response.data.data;
            const req = data.requirements;
            reopenMode = Boolean(data.reopen_mode);
            savedDbHasPassword = Boolean(data.database?.has_password);
            savedDbSource = data.database?.source ?? null;
            savedDbDriver = data.database?.driver ?? null;

            setHidden(backBtn, !reopenMode);
            if (brandWrap) {
                brandWrap.classList.toggle('mx-auto', !reopenMode);
            }
            setHidden(dbSkipBtn, !(reopenMode && data.database_ready));
            setHidden(adminAutoLoginWrap, reopenMode);

            if (reopenMode && data.admin) {
                const nikInput = root?.querySelector<HTMLInputElement>('#setup-admin-nik');
                const nameInput = root?.querySelector<HTMLInputElement>('#setup-admin-name');
                const passInput = root?.querySelector<HTMLInputElement>('#setup-admin-password');
                const confirmInput = root?.querySelector<HTMLInputElement>('#setup-admin-password-confirm');
                if (nikInput && !nikInput.value) nikInput.value = data.admin.nik;
                if (nameInput && !nameInput.value) nameInput.value = data.admin.name;
                if (passInput) {
                    passInput.required = false;
                    passInput.placeholder = 'Kosongkan jika tidak diubah';
                }
                if (confirmInput) {
                    confirmInput.required = false;
                    confirmInput.placeholder = 'Kosongkan jika tidak diubah';
                }
                const submitLabel = adminSubmitBtn?.querySelector('span');
                if (submitLabel) submitLabel.textContent = 'Simpan & Selesai';
            }

            availableDrivers = {
                sqlite: req.drivers.sqlite.available,
                sqlsrv: req.drivers.sqlsrv.available,
            };

            if (reqList) {
                reqList.replaceChildren(
                    buildRequirementItem(`PHP ${req.php_version}`, 'Minimal 8.3', req.php_ok),
                    buildRequirementItem('APP_KEY', req.app_key_set ? 'Terpasang' : 'Belum diisi', req.app_key_set),
                    buildRequirementItem('Folder storage/', req.storage_writable ? 'Writable' : 'Tidak dapat ditulis', req.storage_writable),
                    buildRequirementItem(
                        'Ekstensi PHP',
                        `OpenSSL · Mbstring · Zip`,
                        req.extensions.openssl && req.extensions.mbstring && req.extensions.zip,
                        !req.extensions.zip && req.extensions.openssl && req.extensions.mbstring,
                    ),
                    buildRequirementItem(
                        'Driver Database',
                        `pdo_sqlite: ${req.drivers.sqlite.available ? 'OK' : '—'} · pdo_sqlsrv: ${req.drivers.sqlsrv.available ? 'OK' : '—'}`,
                        req.drivers.sqlite.available || req.drivers.sqlsrv.available,
                    ),
                );
            }

            // Update driver badges & card availability on Step 2
            (['sqlite', 'sqlsrv'] as DriverName[]).forEach((driver) => {
                const available = availableDrivers[driver];
                const badge = root?.querySelector<HTMLElement>(`[data-driver-badge="${driver}"]`);
                const card = root?.querySelector<HTMLElement>(`[data-driver-card="${driver}"]`);
                const radio = card?.querySelector<HTMLInputElement>('input[type="radio"]');

                if (badge) {
                    badge.className = available ? 'badge bg-label-success' : 'badge bg-label-secondary';
                    badge.textContent = available ? 'Tersedia' : 'Belum terpasang';
                }
                if (card) card.classList.toggle('is-disabled', !available);
                if (radio) radio.disabled = !available;
            });

            if (sqliteInput && !sqliteInput.value.trim()) {
                sqliteInput.value = data.default_sqlite_path;
            }

            if (data.database) {
                const savedDriver = data.database.driver === 'sqlsrv' ? 'sqlsrv' : 'sqlite';
                if (availableDrivers[savedDriver]) {
                    selectDriver(savedDriver);
                }
                if (savedDriver === 'sqlite' && data.database.database && sqliteInput) {
                    sqliteInput.value = data.database.database;
                }
                if (savedDriver === 'sqlsrv') {
                    const setVal = (sel: string, val: string | null) => {
                        const input = root?.querySelector<HTMLInputElement>(sel);
                        if (input && val !== null) input.value = val;
                    };
                    setVal('#setup-sqlsrv-host', data.database.host);
                    setVal('#setup-sqlsrv-port', data.database.port ?? '');
                    setVal('#setup-sqlsrv-database', data.database.database);
                    setVal('#setup-sqlsrv-username', data.database.username ?? '');
                    setVal('#setup-sqlsrv-timeout', String(data.database.login_timeout ?? 15));
                    const encCheck = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-encrypt');
                    const trustCheck = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-trust');
                    const passInput = root?.querySelector<HTMLInputElement>('#setup-sqlsrv-password');
                    if (encCheck) encCheck.checked = data.database.encrypt !== false;
                    if (trustCheck) trustCheck.checked = Boolean(data.database.trust_server_certificate);
                    if (passInput && data.database.source === 'runtime' && data.database.has_password) {
                        passInput.placeholder = 'Tersimpan';
                    }
                }
                applyDatabaseSummary(data.database);
            } else if (!availableDrivers.sqlite && availableDrivers.sqlsrv) {
                selectDriver('sqlsrv');
            } else {
                selectDriver('sqlite');
            }

            if (data.smtp) {
                const hostInput = root?.querySelector<HTMLInputElement>('#setup-smtp-host');
                const portInput = root?.querySelector<HTMLInputElement>('#setup-smtp-port');
                const userInput = root?.querySelector<HTMLInputElement>('#setup-smtp-username');
                const fromAddr = root?.querySelector<HTMLInputElement>('#setup-smtp-from-address');
                const fromName = root?.querySelector<HTMLInputElement>('#setup-smtp-from-name');
                if (hostInput && data.smtp.host) hostInput.value = data.smtp.host;
                if (portInput && data.smtp.port) portInput.value = String(data.smtp.port);
                if (smtpEncryption && data.smtp.encryption) smtpEncryption.value = data.smtp.encryption;
                if (userInput && data.smtp.username) userInput.value = data.smtp.username;
                if (fromAddr && data.smtp.from_address) fromAddr.value = data.smtp.from_address;
                if (fromName && data.smtp.from_name) fromName.value = data.smtp.from_name;
                syncSmtpCredentialsVisibility();
                if (data.smtp_configured) {
                    applySmtpSummary(data.smtp.host, data.smtp.port);
                }
            }

            setHidden(reqWarning, req.ready);
            if (reqNextBtn) reqNextBtn.disabled = !req.ready;

            setHidden(reqLoading, true);
            setHidden(reqContent, false);
        } catch (error) {
            setHidden(reqLoading, true);
            if (reqErrorMessage) reqErrorMessage.textContent = apiMessage(error);
            setHidden(reqError, false);
        }
    }

    // Navigation & interactive listeners
    root.querySelector<HTMLButtonElement>('[data-req-retry]')?.addEventListener('click', () => {
        void loadStatus();
    });
    root.querySelector<HTMLButtonElement>('[data-req-refresh]')?.addEventListener('click', () => {
        void loadStatus();
    });

    reqNextBtn?.addEventListener('click', () => goToStep(2));

    backBtn?.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        setButtonBusy(backBtn, true, 'Menutup…');
        try {
            await ensureCsrfCookie();
            const response = await http.post<{ data: { redirect_url: string } }>(
                closeUrl,
                {},
                { headers: csrfHeaders() },
            );
            window.location.assign(response.data.data.redirect_url || '/admin/it/database');
        } catch {
            window.location.assign('/admin/it/database');
        }
    });

    dbSkipBtn?.addEventListener('click', () => {
        if (busy) return;
        showAlert(dbAlert, null);
        goToStep(3);
    });

    root.querySelectorAll<HTMLButtonElement>('[data-step-prev]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (busy) return;
            const target = Number(btn.dataset.stepPrev) as StepId;
            goToStep(target);
        });
    });

    root.querySelectorAll<HTMLElement>('[data-driver-card]').forEach((card) => {
        card.addEventListener('click', () => {
            const driver = card.dataset.driverCard as DriverName;
            if (!availableDrivers[driver] || busy) return;
            selectDriver(driver);
        });
    });

    dbForm?.addEventListener('input', () => {
        clearFieldErrors(dbForm, 'db');
    });

    dbTestBtn?.addEventListener('click', async () => {
        if (busy || !dbForm) return;
        busy = true;
        clearFieldErrors(dbForm, 'db');
        showAlert(dbAlert, null);
        setButtonBusy(dbTestBtn, true, 'Menguji koneksi…');
        if (dbSubmitBtn) dbSubmitBtn.disabled = true;

        try {
            await ensureCsrfCookie();
            const response = await http.post<{
                data: { message: string; server_version?: string | null };
            }>(dbTestUrl, readDatabasePayload(), { headers: csrfHeaders(), timeout: 60000 });
            const version = response.data.data.server_version
                ? ` (${response.data.data.server_version})`
                : '';
            showAlert(dbAlert, 'success', `${response.data.data.message}${version}`);
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) {
                applyFieldErrors(dbForm, 'db', errors, {
                    database: selectedDriver === 'sqlite' ? 'sqlite_database' : 'sqlsrv_database',
                });
            }
            showAlert(dbAlert, 'danger', apiMessage(error));
        } finally {
            busy = false;
            setButtonBusy(dbTestBtn, false, '');
            if (dbSubmitBtn) dbSubmitBtn.disabled = false;
        }
    });

    dbForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        clearFieldErrors(dbForm, 'db');
        showAlert(dbAlert, null);
        setButtonBusy(dbSubmitBtn, true, 'Membuat tabel…');
        if (dbTestBtn) dbTestBtn.disabled = true;

        try {
            await ensureCsrfCookie();
            const payload = readDatabasePayload();
            const response = await http.post<{
                data: { message: string; database: DatabaseSummary };
            }>(dbConfigureUrl, payload, { headers: csrfHeaders(), timeout: 60000 });

            const db = response.data.data.database;
            applyDatabaseSummary(db);

            showAlert(dbAlert, 'success', response.data.data.message);
            goToStep(3);
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) {
                applyFieldErrors(dbForm, 'db', errors, {
                    database: selectedDriver === 'sqlite' ? 'sqlite_database' : 'sqlsrv_database',
                });
            }
            showAlert(dbAlert, 'danger', apiMessage(error));
        } finally {
            busy = false;
            setButtonBusy(dbSubmitBtn, false, '');
            if (dbTestBtn) dbTestBtn.disabled = false;
        }
    });

    smtpEncryption?.addEventListener('change', syncSmtpCredentialsVisibility);
    syncSmtpCredentialsVisibility();

    smtpForm?.addEventListener('input', () => {
        clearFieldErrors(smtpForm, 'smtp');
    });

    smtpSkipBtn?.addEventListener('click', () => {
        if (busy) return;
        showAlert(smtpAlert, null);
        goToStep(4);
    });

    smtpTestBtn?.addEventListener('click', async () => {
        if (busy || !smtpForm) return;
        busy = true;
        clearFieldErrors(smtpForm, 'smtp');
        showAlert(smtpAlert, null);
        setButtonBusy(smtpTestBtn, true, 'Menguji SMTP…');
        if (smtpSubmitBtn) smtpSubmitBtn.disabled = true;

        try {
            await ensureCsrfCookie();
            const response = await http.post<{ data: { message: string } }>(
                smtpTestUrl,
                readSmtpPayload(),
                { headers: csrfHeaders(), timeout: 30000 },
            );
            showAlert(smtpAlert, 'success', response.data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) {
                applyFieldErrors(smtpForm, 'smtp', errors);
            }
            showAlert(smtpAlert, 'danger', apiMessage(error));
        } finally {
            busy = false;
            setButtonBusy(smtpTestBtn, false, '');
            if (smtpSubmitBtn) smtpSubmitBtn.disabled = false;
        }
    });

    smtpForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        clearFieldErrors(smtpForm, 'smtp');
        showAlert(smtpAlert, null);
        setButtonBusy(smtpSubmitBtn, true, 'Menyimpan…');
        if (smtpTestBtn) smtpTestBtn.disabled = true;

        try {
            await ensureCsrfCookie();
            const smtpPayload = readSmtpPayload();
            const response = await http.post<{ data: { message: string } }>(
                smtpSaveUrl,
                smtpPayload,
                { headers: csrfHeaders() },
            );
            applySmtpSummary(String(smtpPayload.host ?? ''), Number(smtpPayload.port ?? 587));
            showAlert(smtpAlert, 'success', response.data.data.message);
            goToStep(4);
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) {
                applyFieldErrors(smtpForm, 'smtp', errors);
            }
            showAlert(smtpAlert, 'danger', apiMessage(error));
        } finally {
            busy = false;
            setButtonBusy(smtpSubmitBtn, false, '');
            if (smtpTestBtn) smtpTestBtn.disabled = false;
        }
    });

    adminForm?.addEventListener('input', () => {
        clearFieldErrors(adminForm, 'admin');
    });

    adminForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        clearFieldErrors(adminForm, 'admin');
        showAlert(adminAlert, null);
        setButtonBusy(adminSubmitBtn, true, 'Menyelesaikan setup…');

        const nik = root.querySelector<HTMLInputElement>('#setup-admin-nik')?.value.trim() ?? '';
        const name = root.querySelector<HTMLInputElement>('#setup-admin-name')?.value.trim() ?? '';
        const password = root.querySelector<HTMLInputElement>('#setup-admin-password')?.value ?? '';
        const passwordConfirmation =
            root.querySelector<HTMLInputElement>('#setup-admin-password-confirm')?.value ?? '';
        const autoLogin =
            root.querySelector<HTMLInputElement>('#setup-admin-autologin')?.checked ?? true;

        try {
            await ensureCsrfCookie();
            const response = await http.post<{
                data: {
                    admin: { nik: string; name: string; role: string };
                    auto_logged_in: boolean;
                    redirect_url: string;
                };
            }>(
                completeUrl,
                {
                    nik,
                    name,
                    password,
                    password_confirmation: passwordConfirmation,
                    auto_login: autoLogin,
                },
                { headers: csrfHeaders(), timeout: 30000 },
            );

            const result = response.data.data;
            const doneTitle = root.querySelector<HTMLElement>('[data-done-title]');
            const doneSubtitle = root.querySelector<HTMLElement>('[data-done-subtitle]');
            const doneAdmin = root.querySelector<HTMLElement>('[data-done-admin]');
            const doneNik = root.querySelector<HTMLElement>('[data-done-nik]');
            const doneDb = root.querySelector<HTMLElement>('[data-done-db]');
            const doneDbDetail = root.querySelector<HTMLElement>('[data-done-db-detail]');
            const doneSmtp = root.querySelector<HTMLElement>('[data-done-smtp]');
            const doneSmtpDetail = root.querySelector<HTMLElement>('[data-done-smtp-detail]');
            const doneLink = root.querySelector<HTMLAnchorElement>('[data-done-link]');

            if (doneTitle) {
                doneTitle.textContent = reopenMode ? 'Pengaturan Disimpan' : 'Instalasi Selesai';
            }
            if (doneSubtitle) {
                doneSubtitle.textContent = reopenMode
                    ? 'Konfigurasi sistem berhasil diperbarui.'
                    : 'AST DriveHub siap digunakan.';
            }
            if (doneAdmin) {
                doneAdmin.textContent = result.admin.name;
                doneAdmin.title = result.admin.name;
            }
            if (doneNik) doneNik.textContent = `NIK ${result.admin.nik}`;
            if (doneDb) doneDb.textContent = configuredDbEngine;
            if (doneDbDetail) {
                doneDbDetail.textContent = configuredDbDetail;
                doneDbDetail.title = configuredDbTitle || configuredDbDetail;
            }
            if (doneSmtp) doneSmtp.textContent = configuredSmtpStatus;
            if (doneSmtpDetail) {
                doneSmtpDetail.textContent = configuredSmtpDetail;
                doneSmtpDetail.title = configuredSmtpDetail;
            }
            if (doneLink) {
                doneLink.href = result.redirect_url;
                const label = doneLink.querySelector('span');
                if (label) {
                    label.textContent = reopenMode
                        ? 'Kembali ke Pengaturan Database'
                        : result.auto_logged_in
                          ? 'Buka Dashboard IT'
                          : 'Ke Halaman Login';
                }
            }

            goToStep('done');
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) {
                applyFieldErrors(adminForm, 'admin', errors);
            }
            showAlert(adminAlert, 'danger', apiMessage(error));
        } finally {
            busy = false;
            setButtonBusy(adminSubmitBtn, false, '');
        }
    });

    // Keep unused warning away while preserving step tracking
    void currentStep;
    void loadStatus();
}

initSetupWizard();

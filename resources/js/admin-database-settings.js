import { apiErrors, apiMessage, http } from './services/http';
import { notify } from './admin-notifications';

function visible(element, show) {
    if (!element) return;
    element.hidden = !show;
    element.classList.toggle('d-none', !show);
}

function showAlert(el, tone, message = '') {
    if (!el) return;
    el.classList.remove('alert-success', 'alert-danger', 'alert-info', 'alert-warning');
    if (!tone || !message) {
        el.textContent = '';
        visible(el, false);
        return;
    }
    el.classList.add(`alert-${tone}`);
    el.textContent = message;
    visible(el, true);
}

function initPasswordToggles(root) {
    root.querySelectorAll('[data-db-password-toggle]').forEach((button) => {
        button.addEventListener('click', () => {
            const target = document.getElementById(button.dataset.dbPasswordToggle);
            if (!target) return;
            const showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';
            button.setAttribute('aria-pressed', showing ? 'false' : 'true');
            const icon = button.querySelector('i');
            if (icon) {
                icon.classList.toggle('tabler-eye-off', showing);
                icon.classList.toggle('tabler-eye', !showing);
            }
        });
    });
}

export async function initializeDatabaseSettings() {
    const root = document.getElementById('admin-database-settings');
    if (!root) return;

    const loading = root.querySelector('[data-db-loading]');
    const loadError = root.querySelector('[data-db-load-error]');
    const loadMessage = root.querySelector('[data-db-load-message]');
    const content = root.querySelector('[data-db-content]');
    const statusBadge = root.querySelector('[data-db-status-badge]');

    const form = root.querySelector('[data-db-connection-form]');
    const fields = form.querySelector('[data-db-connection-fields]');
    const connectionAlert = form.querySelector('[data-db-connection-alert]');
    const testBtn = form.querySelector('[data-db-connection-test]');
    const saveBtn = form.querySelector('[data-db-connection-save]');
    const sqliteInput = form.querySelector('#admin-db-sqlite-path');
    const sqlsrvPasswordInput = form.querySelector('#admin-db-sqlsrv-password');

    const confirmModalEl = document.getElementById('db-connection-confirm-modal');
    const confirmModal = new window.bootstrap.Modal(confirmModalEl);
    const confirmForm = confirmModalEl.querySelector('[data-db-confirm-form]');
    const confirmTarget = confirmModalEl.querySelector('[data-db-confirm-target]');
    const confirmPasswordInput = confirmModalEl.querySelector('#db-confirm-password');
    const confirmError = confirmModalEl.querySelector('[data-db-confirm-error]');
    const confirmSubmitBtn = confirmModalEl.querySelector('[data-db-confirm-submit]');

    const backupSqliteBtn = root.querySelector('[data-db-backup-sqlite]');
    const importForm = root.querySelector('[data-db-import-form]');
    const importFileInput = root.querySelector('#admin-db-import-file');
    const importFileError = root.querySelector('[data-db-import-file-error]');
    const importAlert = root.querySelector('[data-db-import-alert]');
    const importModalEl = document.getElementById('db-import-confirm-modal');
    const importModal = new window.bootstrap.Modal(importModalEl);
    const importConfirmForm = importModalEl.querySelector('[data-db-import-confirm-form]');
    const importFilename = importModalEl.querySelector('[data-db-import-filename]');
    const importPasswordInput = importModalEl.querySelector('#db-import-password');
    const importPasswordError = importModalEl.querySelector('[data-db-import-password-error]');
    const importSubmitBtn = importModalEl.querySelector('[data-db-import-submit]');

    const maintenanceAlert = root.querySelector('[data-db-maintenance-alert]');
    const demoOpenBtn = root.querySelector('[data-db-demo-open]');
    const demoModalEl = document.getElementById('db-demo-confirm-modal');
    const demoModal = new window.bootstrap.Modal(demoModalEl);
    const demoConfirmForm = demoModalEl.querySelector('[data-db-demo-confirm-form]');
    const demoPasswordInput = demoModalEl.querySelector('#db-demo-password');
    const demoPasswordError = demoModalEl.querySelector('[data-db-demo-password-error]');
    const demoSubmitBtn = demoModalEl.querySelector('[data-db-demo-submit]');

    const clearOpenBtn = root.querySelector('[data-db-clear-open]');
    const clearModalEl = document.getElementById('db-clear-confirm-modal');
    const clearModal = new window.bootstrap.Modal(clearModalEl);
    const clearConfirmForm = clearModalEl.querySelector('[data-db-clear-confirm-form]');
    const clearConfirmInput = clearModalEl.querySelector('#db-clear-confirmation');
    const clearConfirmError = clearModalEl.querySelector('[data-db-clear-confirmation-error]');
    const clearPasswordInput = clearModalEl.querySelector('#db-clear-password');
    const clearPasswordError = clearModalEl.querySelector('[data-db-clear-password-error]');
    const clearSubmitBtn = clearModalEl.querySelector('[data-db-clear-submit]');

    let currentData = null;
    let selectedDriver = 'sqlite';
    let availableDrivers = { sqlite: true, sqlsrv: false };
    let busy = false;

    initPasswordToggles(root);

    function clearFormErrors() {
        form.querySelectorAll('.is-invalid').forEach((el) => {
            el.classList.remove('is-invalid');
            el.removeAttribute('aria-invalid');
        });
        form.querySelectorAll('[data-db-field-error]').forEach((el) => {
            el.textContent = '';
            el.classList.remove('d-block');
        });
    }

    function applyFormErrors(errors) {
        clearFormErrors();
        let firstInvalid = null;
        for (const [field, messages] of Object.entries(errors)) {
            const message = messages[0];
            if (!message) continue;
            const inputName =
                field === 'database'
                    ? selectedDriver === 'sqlite'
                        ? 'sqlite_database'
                        : 'sqlsrv_database'
                    : field;
            const input = form.querySelector(`[name="${inputName}"]`);
            if (input) {
                input.classList.add('is-invalid');
                input.setAttribute('aria-invalid', 'true');
                firstInvalid ??= input;
            }
            const box = form.querySelector(`[data-db-field-error="${field}"]`);
            if (box) {
                box.textContent = message;
                box.classList.add('d-block');
            }
        }
        firstInvalid?.focus();
    }

    function selectDriver(driver) {
        selectedDriver = driver;
        form.querySelectorAll('[data-driver-option]').forEach((option) => {
            const optionDriver = option.dataset.driverOption;
            const radio = option.querySelector('input[type="radio"]');
            const isSelected = optionDriver === driver;
            option.classList.toggle('checked', isSelected);
            if (radio) radio.checked = isSelected;
        });
        visible(form.querySelector('[data-db-section="sqlite"]'), driver === 'sqlite');
        visible(form.querySelector('[data-db-section="sqlsrv"]'), driver === 'sqlsrv');
        clearFormErrors();
        showAlert(connectionAlert, null);
    }

    function readConnectionPayload() {
        if (selectedDriver === 'sqlite') {
            return {
                driver: 'sqlite',
                database: sqliteInput.value.trim() || null,
                foreign_key_constraints: true,
            };
        }

        const host = form.querySelector('#admin-db-sqlsrv-host').value.trim();
        const portRaw = form.querySelector('#admin-db-sqlsrv-port').value.trim();
        const database = form.querySelector('#admin-db-sqlsrv-database').value.trim();
        const timeoutRaw = form.querySelector('#admin-db-sqlsrv-timeout').value.trim();
        const username = form.querySelector('#admin-db-sqlsrv-username').value.trim();
        const password = form.querySelector('#admin-db-sqlsrv-password').value;
        const encrypt = form.querySelector('#admin-db-sqlsrv-encrypt').checked;
        const trust = form.querySelector('#admin-db-sqlsrv-trust').checked;

        const keepExistingPassword =
            password === '' &&
            currentData?.summary?.source === 'runtime' &&
            currentData?.summary?.driver === 'sqlsrv' &&
            currentData?.summary?.has_password === true;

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

    function describeTarget(payload) {
        if (payload.driver === 'sqlite') {
            return `SQLite · ${payload.database || currentData?.default_sqlite_path || 'storage/app/private/drivehub.sqlite'}`;
        }
        const hostPart = payload.port ? `${payload.host}:${payload.port}` : payload.host;
        return `Microsoft SQL Server · ${hostPart || '—'} / ${payload.database || '—'}`;
    }

    function render(data) {
        currentData = data;
        const summary = data.summary;
        const driverLabel = summary.driver === 'sqlsrv' ? 'Microsoft SQL Server' : 'SQLite';

        statusBadge.textContent = data.connected ? 'Terhubung' : 'Terputus';
        statusBadge.className = data.connected
            ? 'badge bg-label-success'
            : 'badge bg-label-danger';

        root.querySelector('[data-db-info-driver]').textContent = driverLabel;
        root.querySelector('[data-db-info-version]').textContent = data.server_version || '—';
        root.querySelector('[data-db-info-source]').textContent =
            summary.source === 'runtime' ? 'Runtime' : '.env';

        const targetText =
            summary.driver === 'sqlsrv'
                ? `${summary.host || '—'}${summary.port ? `:${summary.port}` : ''} · ${summary.database || '—'}`
                : summary.database || '—';
        root.querySelector('[data-db-info-target]').textContent = targetText;
        root.querySelector('[data-db-info-setup-admin]').textContent = data.setup_admin
            ? `${data.setup_admin.name} (${data.setup_admin.nik})`
            : '—';

        availableDrivers = {
            sqlite: Boolean(data.drivers?.sqlite?.available),
            sqlsrv: Boolean(data.drivers?.sqlsrv?.available),
        };

        for (const driver of ['sqlite', 'sqlsrv']) {
            const available = availableDrivers[driver];
            const badge = form.querySelector(`[data-driver-badge="${driver}"]`);
            const radio = form.querySelector(`#admin-db-driver-${driver}`);
            if (badge) {
                badge.className = available ? 'badge bg-label-success' : 'badge bg-label-secondary';
                badge.textContent = available ? 'Tersedia' : 'Belum terpasang';
            }
            if (radio) radio.disabled = !available;
        }

        sqliteInput.value =
            summary.driver === 'sqlite' && summary.database
                ? summary.database
                : data.default_sqlite_path || '';

        form.querySelector('#admin-db-sqlsrv-host').value =
            summary.driver === 'sqlsrv' ? summary.host || '' : '';
        form.querySelector('#admin-db-sqlsrv-port').value =
            summary.driver === 'sqlsrv' ? summary.port || '' : '1433';
        form.querySelector('#admin-db-sqlsrv-database').value =
            summary.driver === 'sqlsrv' ? summary.database || '' : '';
        form.querySelector('#admin-db-sqlsrv-username').value =
            summary.driver === 'sqlsrv' ? summary.username || '' : '';
        sqlsrvPasswordInput.value = '';
        sqlsrvPasswordInput.placeholder =
            summary.source === 'runtime' && summary.driver === 'sqlsrv' && summary.has_password
                ? 'Tersimpan'
                : '';
        form.querySelector('#admin-db-sqlsrv-timeout').value = String(summary.login_timeout || 15);
        form.querySelector('#admin-db-sqlsrv-encrypt').checked =
            summary.driver === 'sqlsrv' ? summary.encrypt !== false : true;
        form.querySelector('#admin-db-sqlsrv-trust').checked =
            summary.driver === 'sqlsrv' ? Boolean(summary.trust_server_certificate) : false;

        const initialDriver = summary.driver === 'sqlsrv' ? 'sqlsrv' : 'sqlite';
        selectDriver(availableDrivers[initialDriver] ? initialDriver : 'sqlite');

        const isSqlite = summary.driver === 'sqlite';
        visible(backupSqliteBtn, isSqlite);
        if (importFileInput) {
            importFileInput.accept = isSqlite ? '.zip,.sqlite,.db' : '.zip';
        }
    }

    async function load() {
        if (busy) return;
        busy = true;
        visible(loading, true);
        visible(content, false);
        visible(loadError, false);
        try {
            const { data } = await http.get(root.dataset.url);
            render(data.data);
            visible(content, true);
        } catch (error) {
            loadMessage.textContent = apiMessage(error);
            visible(loadError, true);
        } finally {
            busy = false;
            visible(loading, false);
        }
    }

    root.querySelector('[data-db-retry]')?.addEventListener('click', () => void load());
    root.querySelector('[data-db-refresh]')?.addEventListener('click', () => void load());

    const openWizardBtn = root.querySelector('[data-db-open-wizard]');
    openWizardBtn?.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        openWizardBtn.disabled = true;
        const label = openWizardBtn.querySelector('span');
        label.textContent = 'Membuka…';
        try {
            await http.get('/auth/csrf-cookie');
            const { data } = await http.post(root.dataset.openWizardUrl);
            window.location.assign(data.data.url || '/setup');
        } catch (error) {
            busy = false;
            openWizardBtn.disabled = false;
            label.textContent = 'Setup Wizard';
            notify('error', apiMessage(error));
        }
    });

    form.querySelectorAll('input[name="driver"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            if (!radio.disabled) selectDriver(radio.value);
        });
    });

    form.addEventListener('input', () => clearFormErrors());

    testBtn.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        clearFormErrors();
        showAlert(connectionAlert, null);
        fields.disabled = true;
        const label = testBtn.querySelector('span');
        label.textContent = 'Menguji…';
        try {
            await http.get('/auth/csrf-cookie');
            const { data } = await http.post(root.dataset.testUrl, readConnectionPayload(), {
                timeout: 60000,
            });
            const extra = data.data.server_version ? ` (${data.data.server_version})` : '';
            const msg = `${data.data.message}${extra}`;
            showAlert(connectionAlert, 'success', msg);
            notify('success', data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (Object.keys(errors).length) applyFormErrors(errors);
            const msg = apiMessage(error);
            showAlert(connectionAlert, 'danger', msg);
            notify('error', msg);
        } finally {
            busy = false;
            fields.disabled = false;
            label.textContent = 'Uji Koneksi';
        }
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (busy) return;
        clearFormErrors();
        showAlert(connectionAlert, null);

        const payload = readConnectionPayload();
        if (payload.driver === 'sqlsrv') {
            const clientErrors = {};
            if (!payload.host) clientErrors.host = ['Host SQL Server wajib diisi.'];
            if (!payload.database) clientErrors.database = ['Nama database SQL Server wajib diisi.'];
            if (Object.keys(clientErrors).length) {
                applyFormErrors(clientErrors);
                return;
            }
        }

        confirmTarget.textContent = describeTarget(payload);
        confirmPasswordInput.value = '';
        confirmPasswordInput.classList.remove('is-invalid');
        confirmError.textContent = '';
        confirmError.classList.remove('d-block');
        confirmModal.show();
        setTimeout(() => confirmPasswordInput.focus(), 180);
    });

    confirmPasswordInput.addEventListener('input', () => {
        confirmPasswordInput.classList.remove('is-invalid');
        confirmError.textContent = '';
        confirmError.classList.remove('d-block');
    });

    confirmForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        const currentPassword = confirmPasswordInput.value;
        if (!currentPassword) {
            confirmPasswordInput.classList.add('is-invalid');
            confirmError.textContent = 'Masukkan kata sandi akun IT Anda untuk konfirmasi.';
            confirmError.classList.add('d-block');
            confirmPasswordInput.focus();
            return;
        }

        busy = true;
        fields.disabled = true;
        confirmSubmitBtn.disabled = true;
        const submitLabel = confirmSubmitBtn.querySelector('span');
        submitLabel.textContent = 'Menerapkan…';

        try {
            await http.get('/auth/csrf-cookie');
            const payload = {
                ...readConnectionPayload(),
                current_password: currentPassword,
            };
            const { data } = await http.put(root.dataset.connectionUrl, payload, {
                timeout: 60000,
            });
            confirmModal.hide();
            notify('success', data.data.message);
            if (data.data.requires_relogin) {
                window.location.replace(data.data.login_url || '/login');
                return;
            }
            render(data.data);
            showAlert(connectionAlert, 'success', data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (errors.current_password?.[0]) {
                confirmPasswordInput.classList.add('is-invalid');
                confirmError.textContent = errors.current_password[0];
                confirmError.classList.add('d-block');
                confirmPasswordInput.focus();
            } else {
                confirmModal.hide();
                if (Object.keys(errors).length) applyFormErrors(errors);
                const msg = apiMessage(error);
                showAlert(connectionAlert, 'danger', msg);
                notify('error', msg);
            }
        } finally {
            busy = false;
            fields.disabled = false;
            confirmSubmitBtn.disabled = false;
            submitLabel.textContent = 'Terapkan';
        }
    });

    importFileInput?.addEventListener('change', () => {
        importFileInput.classList.remove('is-invalid');
        if (importFileError) {
            importFileError.textContent = '';
            importFileError.classList.remove('d-block');
        }
        showAlert(importAlert, null);
    });

    importForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        if (busy) return;
        showAlert(importAlert, null);

        const selectedFile = importFileInput?.files?.[0];
        if (!selectedFile) {
            importFileInput.classList.add('is-invalid');
            importFileError.textContent = 'Pilih file backup terlebih dahulu.';
            importFileError.classList.add('d-block');
            importFileInput.focus();
            return;
        }

        importFilename.textContent = `${selectedFile.name} (${(selectedFile.size / 1024).toFixed(1)} KB)`;
        importPasswordInput.value = '';
        importPasswordInput.classList.remove('is-invalid');
        importPasswordError.textContent = '';
        importPasswordError.classList.remove('d-block');
        importModal.show();
        setTimeout(() => importPasswordInput.focus(), 180);
    });

    importPasswordInput?.addEventListener('input', () => {
        importPasswordInput.classList.remove('is-invalid');
        importPasswordError.textContent = '';
        importPasswordError.classList.remove('d-block');
    });

    importConfirmForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        const selectedFile = importFileInput?.files?.[0];
        const currentPassword = importPasswordInput.value;

        if (!selectedFile) {
            importModal.hide();
            return;
        }

        if (!currentPassword) {
            importPasswordInput.classList.add('is-invalid');
            importPasswordError.textContent = 'Masukkan kata sandi akun IT Anda untuk konfirmasi.';
            importPasswordError.classList.add('d-block');
            importPasswordInput.focus();
            return;
        }

        busy = true;
        importSubmitBtn.disabled = true;
        const label = importSubmitBtn.querySelector('span');
        label.textContent = 'Mengimpor…';

        try {
            await http.get('/auth/csrf-cookie');
            const body = new FormData();
            body.append('file', selectedFile);
            body.append('current_password', currentPassword);

            const { data } = await http.post(root.dataset.importUrl, body, {
                timeout: 120000,
                headers: { 'Content-Type': 'multipart/form-data' },
            });

            importModal.hide();
            importFileInput.value = '';
            notify('success', data.data.message);
            if (data.data.requires_relogin) {
                window.location.replace(data.data.login_url || '/login');
                return;
            }
            render(data.data);
            showAlert(importAlert, 'success', data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (errors.current_password?.[0]) {
                importPasswordInput.classList.add('is-invalid');
                importPasswordError.textContent = errors.current_password[0];
                importPasswordError.classList.add('d-block');
                importPasswordInput.focus();
            } else {
                importModal.hide();
                const msg = errors.file?.[0] || apiMessage(error);
                showAlert(importAlert, 'danger', msg);
                notify('error', msg);
            }
        } finally {
            busy = false;
            importSubmitBtn.disabled = false;
            label.textContent = 'Impor & Ganti Data';
        }
    });

    demoOpenBtn?.addEventListener('click', () => {
        if (busy) return;
        showAlert(maintenanceAlert, null);
        demoPasswordInput.value = '';
        demoPasswordInput.classList.remove('is-invalid');
        demoPasswordError.textContent = '';
        demoPasswordError.classList.remove('d-block');
        demoModal.show();
        setTimeout(() => demoPasswordInput.focus(), 180);
    });

    demoPasswordInput?.addEventListener('input', () => {
        demoPasswordInput.classList.remove('is-invalid');
        demoPasswordError.textContent = '';
        demoPasswordError.classList.remove('d-block');
    });

    demoConfirmForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        const currentPassword = demoPasswordInput.value;
        if (!currentPassword) {
            demoPasswordInput.classList.add('is-invalid');
            demoPasswordError.textContent = 'Masukkan kata sandi akun IT Anda untuk konfirmasi.';
            demoPasswordError.classList.add('d-block');
            demoPasswordInput.focus();
            return;
        }

        busy = true;
        demoSubmitBtn.disabled = true;
        const label = demoSubmitBtn.querySelector('span');
        label.textContent = 'Memuat…';

        try {
            await http.get('/auth/csrf-cookie');
            const { data } = await http.post(
                root.dataset.demoUrl,
                { current_password: currentPassword },
                { timeout: 60000 },
            );
            demoModal.hide();
            render(data.data);
            showAlert(maintenanceAlert, 'success', data.data.message);
            notify('success', data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (errors.current_password?.[0]) {
                demoPasswordInput.classList.add('is-invalid');
                demoPasswordError.textContent = errors.current_password[0];
                demoPasswordError.classList.add('d-block');
                demoPasswordInput.focus();
            } else {
                demoModal.hide();
                const msg = apiMessage(error);
                showAlert(maintenanceAlert, 'danger', msg);
                notify('error', msg);
            }
        } finally {
            busy = false;
            demoSubmitBtn.disabled = false;
            label.textContent = 'Muat Data';
        }
    });

    clearOpenBtn?.addEventListener('click', () => {
        if (busy) return;
        showAlert(maintenanceAlert, null);
        clearConfirmInput.value = '';
        clearConfirmInput.classList.remove('is-invalid');
        clearConfirmError.textContent = '';
        clearConfirmError.classList.remove('d-block');
        clearPasswordInput.value = '';
        clearPasswordInput.classList.remove('is-invalid');
        clearPasswordError.textContent = '';
        clearPasswordError.classList.remove('d-block');
        clearModal.show();
        setTimeout(() => clearConfirmInput.focus(), 180);
    });

    clearConfirmInput?.addEventListener('input', () => {
        clearConfirmInput.classList.remove('is-invalid');
        clearConfirmError.textContent = '';
        clearConfirmError.classList.remove('d-block');
    });

    clearPasswordInput?.addEventListener('input', () => {
        clearPasswordInput.classList.remove('is-invalid');
        clearPasswordError.textContent = '';
        clearPasswordError.classList.remove('d-block');
    });

    clearConfirmForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;

        const confirmation = clearConfirmInput.value.trim();
        const currentPassword = clearPasswordInput.value;
        let invalid = false;

        if (confirmation !== 'BERSIHKAN') {
            clearConfirmInput.classList.add('is-invalid');
            clearConfirmError.textContent = 'Ketik tepat BERSIHKAN (huruf kapital).';
            clearConfirmError.classList.add('d-block');
            invalid = true;
        }
        if (!currentPassword) {
            clearPasswordInput.classList.add('is-invalid');
            clearPasswordError.textContent = 'Masukkan kata sandi akun IT Anda untuk konfirmasi.';
            clearPasswordError.classList.add('d-block');
            invalid = true;
        }
        if (invalid) return;

        busy = true;
        clearSubmitBtn.disabled = true;
        const label = clearSubmitBtn.querySelector('span');
        label.textContent = 'Membersihkan…';

        try {
            await http.get('/auth/csrf-cookie');
            const { data } = await http.post(
                root.dataset.clearUrl,
                { confirmation, current_password: currentPassword },
                { timeout: 60000 },
            );
            clearModal.hide();
            notify('success', data.data.message);
            if (data.data.requires_relogin) {
                window.location.replace(data.data.login_url || '/login');
                return;
            }
            render(data.data);
            showAlert(maintenanceAlert, 'success', data.data.message);
        } catch (error) {
            const errors = apiErrors(error);
            if (errors.confirmation?.[0]) {
                clearConfirmInput.classList.add('is-invalid');
                clearConfirmError.textContent = errors.confirmation[0];
                clearConfirmError.classList.add('d-block');
            }
            if (errors.current_password?.[0]) {
                clearPasswordInput.classList.add('is-invalid');
                clearPasswordError.textContent = errors.current_password[0];
                clearPasswordError.classList.add('d-block');
            }
            if (!errors.confirmation && !errors.current_password) {
                clearModal.hide();
                const msg = apiMessage(error);
                showAlert(maintenanceAlert, 'danger', msg);
                notify('error', msg);
            }
        } finally {
            busy = false;
            clearSubmitBtn.disabled = false;
            label.textContent = 'Bersihkan Semua Data';
        }
    });

    await load();
}

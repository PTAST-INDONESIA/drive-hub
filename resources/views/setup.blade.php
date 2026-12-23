<!DOCTYPE html>
<html lang="id" dir="ltr" data-skin="default" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#183153">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Setup Awal · AST DriveHub</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}?v=ast-original-logo-large" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Public+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;1,300;1,400;1,500;1,600;1,700&display=swap" rel="stylesheet">
    @vite('resources/js/setup-wizard.ts')
</head>
<body class="setup-wizard-body">
    <main
        id="setup-wizard-root"
        class="container py-6 py-md-10 setup-wizard-shell"
        data-status-url="{{ route('api.v1.setup.status') }}"
        data-db-test-url="{{ route('api.v1.setup.database.test') }}"
        data-db-configure-url="{{ route('api.v1.setup.database.configure') }}"
        data-smtp-test-url="{{ route('api.v1.setup.smtp.test') }}"
        data-smtp-save-url="{{ route('api.v1.setup.smtp.save') }}"
        data-complete-url="{{ route('api.v1.setup.complete') }}"
        data-close-url="{{ route('api.v1.setup.close') }}"
        data-login-url="{{ route('login') }}"
    >
        {{-- Header Brand --}}
        <header class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-6">
            <div class="d-inline-flex align-items-center gap-3 mx-auto" data-setup-brand>
                <span class="setup-brand-badge" aria-hidden="true">
                    <span class="setup-brand-mark"></span>
                </span>
                <div class="text-start">
                    <h1 class="h4 fw-bold mb-0">AST DriveHub</h1>
                    <small class="text-body-secondary">Setup Wizard</small>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-label-secondary d-none" data-setup-back hidden>
                <i class="icon-base ti tabler-arrow-left icon-16px me-1" aria-hidden="true"></i>
                <span>Kembali ke Pengaturan</span>
            </button>
        </header>

        {{-- Vuexy bs-stepper Wizard --}}
        <section class="bs-stepper wizard-numbered setup-stepper" data-setup-stepper aria-label="Setup Awal AST DriveHub">
            <div class="bs-stepper-header" role="tablist">
                <div class="step active" data-step-indicator="1">
                    <button type="button" class="step-trigger" role="tab" aria-selected="true" tabindex="-1">
                        <span class="bs-stepper-circle">
                            <span class="setup-step-num">1</span>
                            <i class="icon-base ti tabler-check setup-step-check" aria-hidden="true"></i>
                        </span>
                        <span class="bs-stepper-label">
                            <span class="bs-stepper-title">Kesiapan</span>
                        </span>
                    </button>
                </div>
                <div class="line" aria-hidden="true">
                    <i class="icon-base ti tabler-chevron-right"></i>
                </div>
                <div class="step" data-step-indicator="2">
                    <button type="button" class="step-trigger" role="tab" aria-selected="false" tabindex="-1">
                        <span class="bs-stepper-circle">
                            <span class="setup-step-num">2</span>
                            <i class="icon-base ti tabler-check setup-step-check" aria-hidden="true"></i>
                        </span>
                        <span class="bs-stepper-label">
                            <span class="bs-stepper-title">Database</span>
                        </span>
                    </button>
                </div>
                <div class="line" aria-hidden="true">
                    <i class="icon-base ti tabler-chevron-right"></i>
                </div>
                <div class="step" data-step-indicator="3">
                    <button type="button" class="step-trigger" role="tab" aria-selected="false" tabindex="-1">
                        <span class="bs-stepper-circle">
                            <span class="setup-step-num">3</span>
                            <i class="icon-base ti tabler-check setup-step-check" aria-hidden="true"></i>
                        </span>
                        <span class="bs-stepper-label">
                            <span class="bs-stepper-title">SMTP</span>
                        </span>
                    </button>
                </div>
                <div class="line" aria-hidden="true">
                    <i class="icon-base ti tabler-chevron-right"></i>
                </div>
                <div class="step" data-step-indicator="4">
                    <button type="button" class="step-trigger" role="tab" aria-selected="false" tabindex="-1">
                        <span class="bs-stepper-circle">
                            <span class="setup-step-num">4</span>
                            <i class="icon-base ti tabler-check setup-step-check" aria-hidden="true"></i>
                        </span>
                        <span class="bs-stepper-label">
                            <span class="bs-stepper-title">Akun IT</span>
                        </span>
                    </button>
                </div>
            </div>

            <div class="bs-stepper-content">
                {{-- STEP 1: Kesiapan Server --}}
                <div id="step-requirements" class="content active" data-step-panel="1" role="tabpanel">
                    <div class="content-header mb-5">
                        <h2 class="h5 mb-0">Kesiapan Server</h2>
                    </div>

                    <div class="placeholder-glow" data-req-loading role="status">
                        <span class="visually-hidden">Memeriksa server…</span>
                        <span class="placeholder col-12 mb-3 py-3 rounded" aria-hidden="true"></span>
                        <span class="placeholder col-12 mb-3 py-3 rounded" aria-hidden="true"></span>
                        <span class="placeholder col-12 mb-3 py-3 rounded" aria-hidden="true"></span>
                    </div>

                    <div class="alert alert-danger d-none mb-4" data-req-error role="alert" hidden>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <span data-req-error-message>Gagal memeriksa status server.</span>
                            <button type="button" class="btn btn-sm btn-label-danger" data-req-retry>Coba lagi</button>
                        </div>
                    </div>

                    <div class="d-none" data-req-content hidden>
                        <ul class="list-group mb-5" data-req-list></ul>

                        <div class="alert alert-warning d-none mb-5" data-req-warning role="alert" hidden>
                            <i class="icon-base ti tabler-alert-triangle me-2" aria-hidden="true"></i>
                            <span>Persyaratan wajib belum terpenuhi.</span>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-2">
                            <button type="button" class="btn btn-label-secondary" data-req-refresh>
                                <i class="icon-base ti tabler-refresh icon-18px me-2" aria-hidden="true"></i>
                                <span>Periksa Ulang</span>
                            </button>
                            <button type="button" class="btn btn-primary" data-step-next="2" disabled>
                                <span>Lanjut</span>
                                <i class="icon-base ti tabler-arrow-right icon-18px ms-2" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                </div>

                {{-- STEP 2: Database --}}
                <div id="step-database" class="content" data-step-panel="2" role="tabpanel">
                    <div class="content-header mb-5">
                        <h2 class="h5 mb-0">Database</h2>
                    </div>

                    <form data-db-form novalidate>
                        <div class="row g-4 mb-5">
                            <div class="col-md-6">
                                <label class="setup-driver-card is-selected" data-driver-card="sqlite">
                                    <input type="radio" class="form-check-input" name="driver" value="sqlite" checked>
                                    <span class="setup-driver-icon" aria-hidden="true">
                                        <i class="icon-base ti tabler-file-database icon-md"></i>
                                    </span>
                                    <span class="flex-grow-1 d-flex align-items-center justify-content-between gap-2">
                                        <strong class="text-heading">SQLite</strong>
                                        <span class="badge bg-label-success" data-driver-badge="sqlite">Tersedia</span>
                                    </span>
                                </label>
                            </div>
                            <div class="col-md-6">
                                <label class="setup-driver-card" data-driver-card="sqlsrv">
                                    <input type="radio" class="form-check-input" name="driver" value="sqlsrv">
                                    <span class="setup-driver-icon" aria-hidden="true">
                                        <i class="icon-base ti tabler-server icon-md"></i>
                                    </span>
                                    <span class="flex-grow-1 d-flex align-items-center justify-content-between gap-2">
                                        <strong class="text-heading">Microsoft SQL Server</strong>
                                        <span class="badge bg-label-secondary" data-driver-badge="sqlsrv">Memeriksa…</span>
                                    </span>
                                </label>
                            </div>
                        </div>

                        {{-- SQLite Fields --}}
                        <div class="row g-4 mb-5" data-db-section="sqlite">
                            <div class="col-12">
                                <label class="form-label" for="setup-sqlite-path">Path File SQLite</label>
                                <input id="setup-sqlite-path" class="form-control" name="sqlite_database" type="text" maxlength="512" aria-describedby="setup-sqlite-path-error">
                                <div id="setup-sqlite-path-error" class="invalid-feedback" data-db-field-error="database"></div>
                            </div>
                        </div>

                        {{-- SQL Server Fields --}}
                        <div class="row g-4 mb-5 d-none" data-db-section="sqlsrv" hidden>
                            <div class="col-md-8">
                                <label class="form-label" for="setup-sqlsrv-host">Host</label>
                                <input id="setup-sqlsrv-host" class="form-control" name="host" type="text" maxlength="255" placeholder="192.168.1.50" aria-describedby="setup-sqlsrv-host-error">
                                <div id="setup-sqlsrv-host-error" class="invalid-feedback" data-db-field-error="host"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="setup-sqlsrv-port">Port</label>
                                <input id="setup-sqlsrv-port" class="form-control" name="port" type="number" min="1" max="65535" value="1433" placeholder="1433" aria-describedby="setup-sqlsrv-port-error">
                                <div id="setup-sqlsrv-port-error" class="invalid-feedback" data-db-field-error="port"></div>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label" for="setup-sqlsrv-database">Nama Database</label>
                                <input id="setup-sqlsrv-database" class="form-control" name="sqlsrv_database" type="text" maxlength="128" placeholder="DRIVER_HUB" aria-describedby="setup-sqlsrv-database-error">
                                <div id="setup-sqlsrv-database-error" class="invalid-feedback" data-db-field-error="database"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="setup-sqlsrv-timeout">Timeout (detik)</label>
                                <input id="setup-sqlsrv-timeout" class="form-control" name="login_timeout" type="number" min="3" max="60" value="15" aria-describedby="setup-sqlsrv-timeout-error">
                                <div id="setup-sqlsrv-timeout-error" class="invalid-feedback" data-db-field-error="login_timeout"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-sqlsrv-username">Username</label>
                                <input id="setup-sqlsrv-username" class="form-control" name="username" type="text" maxlength="128" autocomplete="off" aria-describedby="setup-sqlsrv-username-error">
                                <div id="setup-sqlsrv-username-error" class="invalid-feedback" data-db-field-error="username"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-sqlsrv-password">Kata Sandi</label>
                                <div class="input-group input-group-merge">
                                    <input id="setup-sqlsrv-password" class="form-control" name="password" type="password" maxlength="1024" autocomplete="new-password" aria-describedby="setup-sqlsrv-password-error">
                                    <button class="input-group-text" type="button" data-password-toggle="setup-sqlsrv-password" aria-label="Tampilkan kata sandi database" aria-pressed="false">
                                        <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div id="setup-sqlsrv-password-error" class="invalid-feedback" data-db-field-error="password"></div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-1">
                                    <input id="setup-sqlsrv-encrypt" class="form-check-input" type="checkbox" name="encrypt" checked>
                                    <label class="form-check-label" for="setup-sqlsrv-encrypt">Enkripsi TLS (Encrypt)</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-1">
                                    <input id="setup-sqlsrv-trust" class="form-check-input" type="checkbox" name="trust_server_certificate">
                                    <label class="form-check-label" for="setup-sqlsrv-trust">Trust Server Certificate</label>
                                </div>
                            </div>
                        </div>

                        <div class="alert d-none mb-5" data-db-alert role="alert" hidden></div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-2">
                            <button type="button" class="btn btn-label-secondary" data-step-prev="1">
                                <i class="icon-base ti tabler-arrow-left icon-18px me-2" aria-hidden="true"></i>
                                <span>Kembali</span>
                            </button>
                            <div class="d-flex flex-wrap gap-3">
                                <button type="button" class="btn btn-label-secondary d-none" data-db-skip hidden>
                                    <span>Lewati</span>
                                </button>
                                <button type="button" class="btn btn-outline-primary" data-db-test>
                                    <i class="icon-base ti tabler-plug icon-18px me-2" aria-hidden="true"></i>
                                    <span>Uji Koneksi</span>
                                </button>
                                <button type="submit" class="btn btn-primary" data-db-submit>
                                    <i class="icon-base ti tabler-database-cog icon-18px me-2" aria-hidden="true"></i>
                                    <span>Simpan &amp; Buat Tabel</span>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                {{-- STEP 3: Server SMTP (Opsional) --}}
                <div id="step-smtp" class="content" data-step-panel="3" role="tabpanel">
                    <div class="content-header mb-5 d-flex align-items-center gap-2">
                        <h2 class="h5 mb-0">Server SMTP</h2>
                        <span class="badge bg-label-secondary">Opsional</span>
                    </div>

                    <form data-smtp-form novalidate>
                        <div class="row g-4 mb-5">
                            <div class="col-md-6">
                                <label class="form-label" for="setup-smtp-host">Host SMTP</label>
                                <input id="setup-smtp-host" class="form-control" name="host" type="text" maxlength="253" placeholder="smtp.office365.com" aria-describedby="setup-smtp-host-error">
                                <div id="setup-smtp-host-error" class="invalid-feedback" data-smtp-field-error="host"></div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="setup-smtp-port">Port</label>
                                <input id="setup-smtp-port" class="form-control" name="port" type="number" min="1" max="65535" value="587" aria-describedby="setup-smtp-port-error">
                                <div id="setup-smtp-port-error" class="invalid-feedback" data-smtp-field-error="port"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="setup-smtp-encryption">Enkripsi</label>
                                <select id="setup-smtp-encryption" class="form-select" name="encryption" aria-describedby="setup-smtp-encryption-error">
                                    <option value="starttls" selected>STARTTLS</option>
                                    <option value="tls">TLS/SSL</option>
                                    <option value="none">Tanpa enkripsi</option>
                                </select>
                                <div id="setup-smtp-encryption-error" class="invalid-feedback" data-smtp-field-error="encryption"></div>
                            </div>
                        </div>

                        <div class="row g-4 mb-5" data-smtp-credentials>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-smtp-username">Username</label>
                                <input id="setup-smtp-username" class="form-control" name="username" type="text" maxlength="254" autocomplete="off" aria-describedby="setup-smtp-username-error">
                                <div id="setup-smtp-username-error" class="invalid-feedback" data-smtp-field-error="username"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-smtp-password">Kata Sandi</label>
                                <div class="input-group input-group-merge">
                                    <input id="setup-smtp-password" class="form-control" name="password" type="password" maxlength="1024" autocomplete="new-password" aria-describedby="setup-smtp-password-error">
                                    <button class="input-group-text" type="button" data-password-toggle="setup-smtp-password" aria-label="Tampilkan kata sandi SMTP" aria-pressed="false">
                                        <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div id="setup-smtp-password-error" class="invalid-feedback" data-smtp-field-error="password"></div>
                            </div>
                        </div>

                        <div class="row g-4 border-top pt-4 mb-5">
                            <div class="col-md-6">
                                <label class="form-label" for="setup-smtp-from-address">Email Pengirim</label>
                                <input id="setup-smtp-from-address" class="form-control" name="from_address" type="email" maxlength="254" placeholder="drivehub@astindonesia.co.id" aria-describedby="setup-smtp-from-address-error">
                                <div id="setup-smtp-from-address-error" class="invalid-feedback" data-smtp-field-error="from_address"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-smtp-from-name">Nama Pengirim</label>
                                <input id="setup-smtp-from-name" class="form-control" name="from_name" type="text" maxlength="150" value="AST DriveHub" aria-describedby="setup-smtp-from-name-error">
                                <div id="setup-smtp-from-name-error" class="invalid-feedback" data-smtp-field-error="from_name"></div>
                            </div>
                        </div>

                        <div class="alert d-none mb-5" data-smtp-alert role="alert" hidden></div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-2">
                            <button type="button" class="btn btn-label-secondary" data-step-prev="2">
                                <i class="icon-base ti tabler-arrow-left icon-18px me-2" aria-hidden="true"></i>
                                <span>Kembali</span>
                            </button>
                            <div class="d-flex flex-wrap gap-3">
                                <button type="button" class="btn btn-label-secondary" data-smtp-skip>
                                    <span>Lewati</span>
                                </button>
                                <button type="button" class="btn btn-outline-primary" data-smtp-test>
                                    <i class="icon-base ti tabler-plug icon-18px me-2" aria-hidden="true"></i>
                                    <span>Tes Koneksi</span>
                                </button>
                                <button type="submit" class="btn btn-primary" data-smtp-submit>
                                    <span>Simpan &amp; Lanjut</span>
                                    <i class="icon-base ti tabler-arrow-right icon-18px ms-2" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                {{-- STEP 4: Akun IT Pertama --}}
                <div id="step-admin" class="content" data-step-panel="4" role="tabpanel">
                    <div class="content-header mb-5">
                        <h2 class="h5 mb-0">Akun IT Pertama</h2>
                    </div>

                    <form data-admin-form novalidate>
                        <div class="row g-4 mb-5">
                            <div class="col-md-5">
                                <label class="form-label" for="setup-admin-nik">NIK</label>
                                <input id="setup-admin-nik" class="form-control" name="nik" type="text" maxlength="50" placeholder="IT001" autocomplete="username" required aria-describedby="setup-admin-nik-error">
                                <div id="setup-admin-nik-error" class="invalid-feedback" data-admin-field-error="nik"></div>
                            </div>
                            <div class="col-md-7">
                                <label class="form-label" for="setup-admin-name">Nama Lengkap</label>
                                <input id="setup-admin-name" class="form-control" name="name" type="text" maxlength="255" placeholder="Admin IT" autocomplete="name" required aria-describedby="setup-admin-name-error">
                                <div id="setup-admin-name-error" class="invalid-feedback" data-admin-field-error="name"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-admin-password">Kata Sandi</label>
                                <div class="input-group input-group-merge">
                                    <input id="setup-admin-password" class="form-control" name="password" type="password" minlength="8" maxlength="72" placeholder="Minimal 8 karakter" autocomplete="new-password" required aria-describedby="setup-admin-password-error">
                                    <button class="input-group-text" type="button" data-password-toggle="setup-admin-password" aria-label="Tampilkan kata sandi" aria-pressed="false">
                                        <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div id="setup-admin-password-error" class="invalid-feedback" data-admin-field-error="password"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="setup-admin-password-confirm">Konfirmasi Kata Sandi</label>
                                <div class="input-group input-group-merge">
                                    <input id="setup-admin-password-confirm" class="form-control" name="password_confirmation" type="password" minlength="8" maxlength="72" autocomplete="new-password" required aria-describedby="setup-admin-password-confirm-error">
                                    <button class="input-group-text" type="button" data-password-toggle="setup-admin-password-confirm" aria-label="Tampilkan konfirmasi kata sandi" aria-pressed="false">
                                        <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div id="setup-admin-password-confirm-error" class="invalid-feedback" data-admin-field-error="password_confirmation"></div>
                            </div>
                            <div class="col-12" data-admin-autologin-wrap>
                                <div class="form-check">
                                    <input id="setup-admin-autologin" class="form-check-input" type="checkbox" name="auto_login" checked>
                                    <label class="form-check-label" for="setup-admin-autologin">Langsung masuk ke Dashboard IT</label>
                                </div>
                            </div>
                        </div>

                        <div class="alert d-none mb-5" data-admin-alert role="alert" hidden></div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-2">
                            <button type="button" class="btn btn-label-secondary" data-step-prev="3">
                                <i class="icon-base ti tabler-arrow-left icon-18px me-2" aria-hidden="true"></i>
                                <span>Kembali</span>
                            </button>
                            <button type="submit" class="btn btn-primary" data-admin-submit>
                                <i class="icon-base ti tabler-check icon-18px me-2" aria-hidden="true"></i>
                                <span>Selesaikan Setup</span>
                            </button>
                        </div>
                    </form>
                </div>

                {{-- SELESAI --}}
                <div id="step-complete" class="content setup-done-panel" data-step-panel="done" role="tabpanel">
                    <div class="setup-done-hero text-center">
                        <div class="setup-done-emblem mx-auto mb-3" aria-hidden="true">
                            <i class="icon-base ti tabler-check"></i>
                        </div>
                        <h2 class="h4 fw-semibold text-heading mb-1" data-done-title>Instalasi Selesai</h2>
                        <p class="text-body-secondary mb-0" data-done-subtitle>AST DriveHub siap digunakan.</p>
                    </div>

                    <div class="setup-done-summary border rounded-3 overflow-hidden my-6">
                        <div class="row g-0 text-start">
                            <div class="col-md-4 setup-done-cell">
                                <div class="setup-done-kicker mb-2">
                                    <i class="icon-base ti tabler-user-shield" aria-hidden="true"></i>
                                    <span>Akun IT</span>
                                </div>
                                <div class="fw-semibold text-heading text-truncate" data-done-admin>—</div>
                                <div class="small text-body-secondary font-monospace mt-1" data-done-nik>—</div>
                            </div>
                            <div class="col-md-4 setup-done-cell">
                                <div class="setup-done-kicker mb-2">
                                    <i class="icon-base ti tabler-database" aria-hidden="true"></i>
                                    <span>Database</span>
                                </div>
                                <div class="fw-semibold text-heading text-truncate" data-done-db>—</div>
                                <div class="small text-body-secondary font-monospace text-truncate mt-1" data-done-db-detail>—</div>
                            </div>
                            <div class="col-md-4 setup-done-cell">
                                <div class="setup-done-kicker mb-2">
                                    <i class="icon-base ti tabler-mail" aria-hidden="true"></i>
                                    <span>Server SMTP</span>
                                </div>
                                <div class="fw-semibold text-heading text-truncate" data-done-smtp>Belum diatur</div>
                                <div class="small text-body-secondary text-truncate mt-1" data-done-smtp-detail>Dapat diatur di menu IT</div>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-center">
                        <a class="btn btn-primary setup-done-cta" href="{{ route('login') }}" data-done-link>
                            <span>Buka Dashboard IT</span>
                            <i class="icon-base ti tabler-arrow-right icon-18px ms-2" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>
            </div>
        </section>

        <footer class="text-center text-body-secondary small mt-5">
            &copy; {{ date('Y') }} PT AST Indonesia · AST DriveHub
        </footer>
    </main>
</body>
</html>

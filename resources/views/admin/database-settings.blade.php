{{-- Vuexy IT database settings workspace. --}}
<div
    id="admin-database-settings"
    class="d-flex flex-column gap-6"
    data-url="{{ route('api.v1.admin.database.show') }}"
    data-test-url="{{ route('api.v1.admin.database.test') }}"
    data-connection-url="{{ route('api.v1.admin.database.connection.update') }}"
    data-backup-url="{{ route('api.v1.admin.database.backup') }}"
    data-import-url="{{ route('api.v1.admin.database.import') }}"
    data-demo-url="{{ route('api.v1.admin.database.demo') }}"
    data-clear-url="{{ route('api.v1.admin.database.clear') }}"
    data-open-wizard-url="{{ route('api.v1.admin.database.open-wizard') }}"
>
    {{-- Loading Skeleton --}}
    <section class="card" data-db-loading role="status">
        <div class="card-body placeholder-glow">
            <span class="visually-hidden">Memuat pengaturan database…</span>
            <span class="placeholder col-4 mb-4 py-2" aria-hidden="true"></span>
            <span class="placeholder col-12 mb-3 py-3" aria-hidden="true"></span>
            <span class="placeholder col-12 py-3" aria-hidden="true"></span>
        </div>
    </section>

    {{-- Load Error --}}
    <div class="alert alert-danger d-none mb-0" data-db-load-error role="alert" hidden>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <span data-db-load-message>Gagal memuat status database.</span>
            <button type="button" class="btn btn-sm btn-label-danger" data-db-retry>Coba lagi</button>
        </div>
    </div>

    {{-- Main Content --}}
    <div class="d-none d-flex flex-column gap-6" data-db-content hidden>
        {{-- Card 1: Status Database Aktif --}}
        <section class="card" aria-labelledby="db-status-heading">
            <div class="card-header border-bottom d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3">
                    <h2 class="card-title h5 mb-0" id="db-status-heading">Status Database</h2>
                    <span class="badge bg-label-success" data-db-status-badge>Terhubung</span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-db-open-wizard>
                        <i class="icon-base ti tabler-wand icon-16px me-1" aria-hidden="true"></i>
                        <span>Setup Wizard</span>
                    </button>
                    <button type="button" class="btn btn-sm btn-label-secondary" data-db-refresh>
                        <i class="icon-base ti tabler-refresh icon-16px me-1" aria-hidden="true"></i>
                        <span>Muat ulang</span>
                    </button>
                </div>
            </div>
            <div class="card-body pt-6">
                <div class="row g-4">
                    <div class="col-md-3">
                        <small class="text-body-secondary d-block mb-1">Database</small>
                        <div class="fw-semibold text-heading" data-db-info-driver>—</div>
                    </div>
                    <div class="col-md-3">
                        <small class="text-body-secondary d-block mb-1">Versi</small>
                        <div class="fw-medium text-heading" data-db-info-version>—</div>
                    </div>
                    <div class="col-md-3">
                        <small class="text-body-secondary d-block mb-1">Sumber</small>
                        <div class="fw-medium text-heading" data-db-info-source>—</div>
                    </div>
                    <div class="col-md-3">
                        <small class="text-body-secondary d-block mb-1">Akun IT Utama</small>
                        <div class="fw-medium text-heading" data-db-info-setup-admin>—</div>
                    </div>
                    <div class="col-12">
                        <small class="text-body-secondary d-block mb-1">Host / Lokasi File</small>
                        <div class="fw-medium text-heading text-break" data-db-info-target>—</div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Card 2: Koneksi Database --}}
        <section class="card" aria-labelledby="db-connection-heading">
            <div class="card-header border-bottom">
                <h2 class="card-title h5 mb-0" id="db-connection-heading">Koneksi Database</h2>
            </div>
            <div class="card-body pt-6">
                <form data-db-connection-form novalidate>
                    <fieldset data-db-connection-fields>
                        <div class="row g-4 mb-6">
                            <div class="col-md-6">
                                <div class="form-check custom-option custom-option-basic" data-driver-option="sqlite">
                                    <label class="form-check-label custom-option-content" for="admin-db-driver-sqlite">
                                        <input id="admin-db-driver-sqlite" class="form-check-input" type="radio" name="driver" value="sqlite" checked>
                                        <span class="custom-option-header pb-0">
                                            <span class="h6 mb-0">SQLite</span>
                                            <span class="badge bg-label-success" data-driver-badge="sqlite">Tersedia</span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check custom-option custom-option-basic" data-driver-option="sqlsrv">
                                    <label class="form-check-label custom-option-content" for="admin-db-driver-sqlsrv">
                                        <input id="admin-db-driver-sqlsrv" class="form-check-input" type="radio" name="driver" value="sqlsrv">
                                        <span class="custom-option-header pb-0">
                                            <span class="h6 mb-0">Microsoft SQL Server</span>
                                            <span class="badge bg-label-secondary" data-driver-badge="sqlsrv">Memeriksa…</span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        {{-- SQLite Fields --}}
                        <div class="row g-5 mb-6" data-db-section="sqlite">
                            <div class="col-12">
                                <label class="form-label" for="admin-db-sqlite-path">Path File SQLite</label>
                                <input id="admin-db-sqlite-path" class="form-control" name="sqlite_database" type="text" maxlength="512" aria-describedby="admin-db-sqlite-error">
                                <div id="admin-db-sqlite-error" class="invalid-feedback" data-db-field-error="database"></div>
                            </div>
                        </div>

                        {{-- SQL Server Fields --}}
                        <div class="row g-5 mb-6 d-none" data-db-section="sqlsrv" hidden>
                            <div class="col-md-8">
                                <label class="form-label" for="admin-db-sqlsrv-host">Host</label>
                                <input id="admin-db-sqlsrv-host" class="form-control" name="host" type="text" maxlength="255" placeholder="192.168.1.50" aria-describedby="admin-db-sqlsrv-host-error">
                                <div id="admin-db-sqlsrv-host-error" class="invalid-feedback" data-db-field-error="host"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="admin-db-sqlsrv-port">Port</label>
                                <input id="admin-db-sqlsrv-port" class="form-control" name="port" type="number" min="1" max="65535" placeholder="1433" aria-describedby="admin-db-sqlsrv-port-error">
                                <div id="admin-db-sqlsrv-port-error" class="invalid-feedback" data-db-field-error="port"></div>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label" for="admin-db-sqlsrv-database">Nama Database</label>
                                <input id="admin-db-sqlsrv-database" class="form-control" name="sqlsrv_database" type="text" maxlength="128" placeholder="DRIVER_HUB" aria-describedby="admin-db-sqlsrv-database-error">
                                <div id="admin-db-sqlsrv-database-error" class="invalid-feedback" data-db-field-error="database"></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="admin-db-sqlsrv-timeout">Timeout (detik)</label>
                                <input id="admin-db-sqlsrv-timeout" class="form-control" name="login_timeout" type="number" min="3" max="60" value="15" aria-describedby="admin-db-sqlsrv-timeout-error">
                                <div id="admin-db-sqlsrv-timeout-error" class="invalid-feedback" data-db-field-error="login_timeout"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="admin-db-sqlsrv-username">Username</label>
                                <input id="admin-db-sqlsrv-username" class="form-control" name="username" type="text" maxlength="128" autocomplete="off" aria-describedby="admin-db-sqlsrv-username-error">
                                <div id="admin-db-sqlsrv-username-error" class="invalid-feedback" data-db-field-error="username"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="admin-db-sqlsrv-password">Kata Sandi</label>
                                <div class="input-group input-group-merge form-password-toggle">
                                    <input id="admin-db-sqlsrv-password" class="form-control" name="password" type="password" maxlength="1024" autocomplete="new-password" aria-describedby="admin-db-sqlsrv-password-error">
                                    <button class="input-group-text" type="button" data-db-password-toggle="admin-db-sqlsrv-password" aria-label="Tampilkan kata sandi database" aria-pressed="false">
                                        <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div id="admin-db-sqlsrv-password-error" class="invalid-feedback" data-db-field-error="password"></div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input id="admin-db-sqlsrv-encrypt" class="form-check-input" type="checkbox" name="encrypt" checked>
                                    <label class="form-check-label" for="admin-db-sqlsrv-encrypt">Enkripsi TLS (Encrypt)</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input id="admin-db-sqlsrv-trust" class="form-check-input" type="checkbox" name="trust_server_certificate">
                                    <label class="form-check-label" for="admin-db-sqlsrv-trust">Trust Server Certificate</label>
                                </div>
                            </div>
                        </div>

                        <div class="alert d-none mb-5" data-db-connection-alert role="alert" hidden></div>

                        <div class="d-flex flex-wrap gap-3">
                            <button type="submit" class="btn btn-primary" data-db-connection-save>
                                <i class="icon-base ti tabler-device-floppy icon-18px me-2" aria-hidden="true"></i>
                                <span>Terapkan Koneksi</span>
                            </button>
                            <button type="button" class="btn btn-outline-primary" data-db-connection-test>
                                <i class="icon-base ti tabler-plug icon-18px me-2" aria-hidden="true"></i>
                                <span>Uji Koneksi</span>
                            </button>
                        </div>
                    </fieldset>
                </form>
            </div>
        </section>

        {{-- Card 3: Backup & Impor --}}
        <section class="card" aria-labelledby="db-backup-heading">
            <div class="card-header border-bottom">
                <h2 class="card-title h5 mb-0" id="db-backup-heading">Backup &amp; Impor</h2>
            </div>
            <div class="card-body pt-6">
                <div class="row g-6 align-items-start">
                    <div class="col-md-5">
                        <label class="form-label d-block">Backup</label>
                        <div class="d-flex flex-wrap gap-3">
                            <a
                                class="btn btn-primary"
                                href="{{ route('api.v1.admin.database.backup', ['format' => 'zip']) }}"
                                data-db-backup-zip
                            >
                                <i class="icon-base ti tabler-download icon-18px me-2" aria-hidden="true"></i>
                                <span>Unduh Backup (.zip)</span>
                            </a>
                            <a
                                class="btn btn-outline-secondary d-none"
                                href="{{ route('api.v1.admin.database.backup', ['format' => 'sqlite']) }}"
                                data-db-backup-sqlite
                                hidden
                            >
                                <i class="icon-base ti tabler-file-database icon-18px me-2" aria-hidden="true"></i>
                                <span>Unduh .sqlite</span>
                            </a>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <form data-db-import-form novalidate>
                            <label class="form-label" for="admin-db-import-file">Impor Database</label>
                            <div class="d-flex flex-wrap flex-sm-nowrap gap-3 align-items-start">
                                <div class="flex-grow-1 w-100">
                                    <input
                                        id="admin-db-import-file"
                                        class="form-control"
                                        name="file"
                                        type="file"
                                        accept=".zip"
                                        aria-describedby="admin-db-import-file-error"
                                    >
                                    <div id="admin-db-import-file-error" class="invalid-feedback" data-db-import-file-error></div>
                                </div>
                                <button type="submit" class="btn btn-outline-danger flex-shrink-0" data-db-import-open>
                                    <i class="icon-base ti tabler-upload icon-18px me-2" aria-hidden="true"></i>
                                    <span>Impor</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="alert d-none mt-5 mb-0" data-db-import-alert role="alert" hidden></div>
            </div>
        </section>

        {{-- Card 4: Pemeliharaan Data --}}
        <section class="card" aria-labelledby="db-maintenance-heading">
            <div class="card-header border-bottom">
                <h2 class="card-title h5 mb-0" id="db-maintenance-heading">Pemeliharaan Data</h2>
            </div>
            <div class="card-body pt-6">
                <div class="row g-6 align-items-start">
                    <div class="col-md-6">
                        <label class="form-label d-block">Data Contoh (Master)</label>
                        <button type="button" class="btn btn-outline-primary" data-db-demo-open>
                            <i class="icon-base ti tabler-database-import icon-18px me-2" aria-hidden="true"></i>
                            <span>Muat Data Contoh</span>
                        </button>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label d-block">Reset Database</label>
                        <button type="button" class="btn btn-danger" data-db-clear-open>
                            <i class="icon-base ti tabler-trash icon-18px me-2" aria-hidden="true"></i>
                            <span>Bersihkan Database</span>
                        </button>
                    </div>
                </div>
                <div class="alert d-none mt-5 mb-0" data-db-maintenance-alert role="alert" hidden></div>
            </div>
        </section>
    </div>

    {{-- Modal Konfirmasi Ganti Koneksi Database --}}
    <div class="modal fade" id="db-connection-confirm-modal" tabindex="-1" aria-labelledby="db-connection-confirm-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form data-db-confirm-form novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title" id="db-connection-confirm-title">Terapkan Koneksi Database</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <div class="border rounded p-3 mb-4">
                            <div class="small text-body-secondary">Target</div>
                            <div class="fw-semibold text-heading text-break" data-db-confirm-target>—</div>
                        </div>
                        <div>
                            <label class="form-label" for="db-confirm-password">Kata Sandi Akun IT</label>
                            <div class="input-group input-group-merge form-password-toggle">
                                <input id="db-confirm-password" class="form-control" name="current_password" type="password" autocomplete="current-password" required aria-describedby="db-confirm-password-error">
                                <button class="input-group-text" type="button" data-db-password-toggle="db-confirm-password" aria-label="Tampilkan kata sandi IT" aria-pressed="false">
                                    <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div id="db-confirm-password-error" class="invalid-feedback" data-db-confirm-error></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary" data-db-confirm-submit>
                            <span>Terapkan</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Modal Konfirmasi Impor Database --}}
    <div class="modal fade" id="db-import-confirm-modal" tabindex="-1" aria-labelledby="db-import-confirm-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form data-db-import-confirm-form novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title" id="db-import-confirm-title">Impor Database</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-warning mb-4" role="alert">
                            Seluruh data di database aktif akan diganti dengan isi file ini.
                        </div>
                        <div class="border rounded p-3 mb-4">
                            <div class="small text-body-secondary">File</div>
                            <div class="fw-semibold text-heading text-break" data-db-import-filename>—</div>
                        </div>
                        <div>
                            <label class="form-label" for="db-import-password">Kata Sandi Akun IT</label>
                            <div class="input-group input-group-merge form-password-toggle">
                                <input id="db-import-password" class="form-control" name="current_password" type="password" autocomplete="current-password" required aria-describedby="db-import-password-error">
                                <button class="input-group-text" type="button" data-db-password-toggle="db-import-password" aria-label="Tampilkan kata sandi IT" aria-pressed="false">
                                    <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div id="db-import-password-error" class="invalid-feedback" data-db-import-password-error></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger" data-db-import-submit>
                            <span>Impor &amp; Ganti Data</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Modal Konfirmasi Muat Data Contoh --}}
    <div class="modal fade" id="db-demo-confirm-modal" tabindex="-1" aria-labelledby="db-demo-confirm-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form data-db-demo-confirm-form novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title" id="db-demo-confirm-title">Muat Data Contoh</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <div class="border rounded p-3 mb-4 small">
                            Memuat data master contoh: <strong>7 Lokasi, 16 Kendaraan, 15 Driver, 8 User, GA001, SEC001</strong> (tanpa IT001 &amp; tanpa riwayat absensi).
                        </div>
                        <div>
                            <label class="form-label" for="db-demo-password">Kata Sandi Akun IT</label>
                            <div class="input-group input-group-merge form-password-toggle">
                                <input id="db-demo-password" class="form-control" name="current_password" type="password" autocomplete="current-password" required aria-describedby="db-demo-password-error">
                                <button class="input-group-text" type="button" data-db-password-toggle="db-demo-password" aria-label="Tampilkan kata sandi IT" aria-pressed="false">
                                    <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div id="db-demo-password-error" class="invalid-feedback" data-db-demo-password-error></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary" data-db-demo-submit>
                            <span>Muat Data</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Modal Konfirmasi Bersihkan Database --}}
    <div class="modal fade" id="db-clear-confirm-modal" tabindex="-1" aria-labelledby="db-clear-confirm-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form data-db-clear-confirm-form novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-danger" id="db-clear-confirm-title">Bersihkan Database</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-danger mb-4" role="alert">
                            Menghapus seluruh data master, operasional, audit, Server SMTP, dan akun lain. Hanya <strong>Akun IT Utama</strong> yang dipertahankan.
                        </div>
                        <div class="mb-4">
                            <label class="form-label" for="db-clear-confirmation">Ketik <code>BERSIHKAN</code></label>
                            <input id="db-clear-confirmation" class="form-control" name="confirmation" type="text" autocomplete="off" placeholder="BERSIHKAN" required aria-describedby="db-clear-confirmation-error">
                            <div id="db-clear-confirmation-error" class="invalid-feedback" data-db-clear-confirmation-error></div>
                        </div>
                        <div>
                            <label class="form-label" for="db-clear-password">Kata Sandi Akun IT</label>
                            <div class="input-group input-group-merge form-password-toggle">
                                <input id="db-clear-password" class="form-control" name="current_password" type="password" autocomplete="current-password" required aria-describedby="db-clear-password-error">
                                <button class="input-group-text" type="button" data-db-password-toggle="db-clear-password" aria-label="Tampilkan kata sandi IT" aria-pressed="false">
                                    <i class="icon-base ti tabler-eye-off icon-xs" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div id="db-clear-password-error" class="invalid-feedback" data-db-clear-password-error></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger" data-db-clear-submit>
                            <span>Bersihkan Semua Data</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

import { http, apiErrors, apiMessage } from './services/http';
import { notify } from './admin-notifications';
import { coordinatesLabel, initializeAttendanceMap } from './admin-attendance-map';
import {
    escapeTableText as escape,
    normalizeTemplateTable,
    templateTableControl,
    templateTableLanguage,
    templateTableLayout,
    templateTableResponsive,
} from './admin-datatables';

const dayFormat = new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium',
    timeZone: 'Asia/Jakarta',
});
const localDay = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Jakarta' });
const clock = new Intl.DateTimeFormat('id-ID', {
    timeZone: 'Asia/Jakarta',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
});
const preciseClock = new Intl.DateTimeFormat('id-ID', {
    ...clock.resolvedOptions(),
    second: '2-digit',
});
const monthFormat = new Intl.DateTimeFormat('id-ID', {
    timeZone: 'Asia/Jakarta',
    month: 'long',
    year: 'numeric',
});
const number = new Intl.NumberFormat('id-ID');
const dateLabel = (date) => dayFormat.format(new Date(date + 'T00:00:00+07:00'));
const duration = (minutes) =>
    minutes == null ? '—' : `${number.format(Math.floor(minutes / 60))} jam ${minutes % 60} menit`;
const roleLabel = { driver: 'Driver', user: 'User', security: 'Security' };

function reportStatus(row) {
    if (row.status === 'completed') return ['success', 'Selesai'];
    if (row.destination === 'AST') return ['warning', 'Menunggu Security'];
    if (row.destination === 'MESS') return ['warning', 'Menunggu User'];
    return ['info', 'Sedang bekerja'];
}

function reportTime(timestamp, serviceDate, precise = false) {
    if (!timestamp) return '—';
    const date = new Date(timestamp);
    const day = localDay.format(date);
    const time = escape((precise ? preciseClock : clock).format(date).replaceAll('.', ':'));
    return day === serviceDate
        ? time
        : `${time}<small class="d-block text-body-secondary">${escape(dateLabel(day))}</small>`;
}

const driverColumn = {
    data: 'driver',
    className: 'all',
    render: (driver, type) =>
        type === 'display'
            ? `<div class="d-flex flex-column"><span class="text-heading fw-medium">${escape(driver.name)}</span><small>${escape(driver.nik)}</small></div>`
            : driver.name,
};

const durationColumn = {
    data: 'duration_minutes',
    render: (value, type) =>
        type === 'display' ? `<span class="text-nowrap">${duration(value)}</span>` : value,
};

function visible(element, show) {
    element.hidden = !show;
    element.classList.toggle('d-none', !show);
}

function setupReportDownload(pane) {
    const button = pane.querySelector('[data-report-export]');
    if (!button) return () => {};

    const label = button.querySelector('span');
    let filters;
    let downloading = false;

    button.addEventListener('click', async () => {
        if (!filters || downloading) return;
        downloading = true;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        label.textContent = 'Menyiapkan Excel…';
        try {
            const { data, headers } = await http.get(button.dataset.reportExport, {
                params: filters,
                responseType: 'blob',
                timeout: 120000,
            });
            if (!headers['content-type']?.startsWith('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')) {
                notify('error', 'File Excel tidak dapat diunduh. Muat ulang halaman dan coba lagi.');
                return;
            }
            const link = document.createElement('a');
            link.href = URL.createObjectURL(data);
            link.download =
                headers['content-disposition']?.match(/filename="?([^";]+)/)?.[1] ??
                'AST-DriveHub.xlsx';
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        } catch (error) {
            let message = apiMessage(error);
            if (error.response?.data instanceof Blob) {
                const payload = await error.response.data
                    .text()
                    .then(JSON.parse)
                    .catch(() => null);
                if (typeof payload?.message === 'string') message = payload.message;
            }
            notify('error', message);
        } finally {
            downloading = false;
            button.disabled = !filters;
            button.setAttribute('aria-busy', 'false');
            label.textContent = 'Unduh Excel';
        }
    });

    return (params) => {
        filters = params;
        button.disabled = downloading || !params;
    };
}

function setupReportTable(
    pane,
    url,
    columns,
    sortFields,
    readFilters,
    defaultOrder,
    onResult,
    searching = true,
) {
    const form = pane.querySelector('[data-report-filter]');
    const loading = pane.querySelector('[data-report-loading]');
    const errorPanel = pane.querySelector('[data-report-error]');
    const message = pane.querySelector('[data-report-message]');
    const wrapper = pane.querySelector('[data-report-table]');
    const total = pane.querySelector('[data-report-total]');
    const setDownloadFilters = setupReportDownload(pane);
    let filters = readFilters();
    let request;
    let loaded = false;
    visible(wrapper, true);

    const table = new window.DataTable(wrapper.querySelector('table'), {
        serverSide: true,
        processing: true,
        searching,
        searchDelay: 300,
        order: [defaultOrder],
        columns: [templateTableControl, ...columns],
        responsive: templateTableResponsive((row) => row.driver.name),
        layout: templateTableLayout('Cari Driver / NIK'),
        language: {
            ...templateTableLanguage,
            emptyTable: 'Tidak ada rekap yang sesuai.',
            zeroRecords: 'Tidak ada rekap yang sesuai.',
            aria: {
                ...templateTableLanguage.aria,
                orderable: 'Urutkan kolom',
                orderableReverse: 'Balik urutan kolom',
                orderableRemove: 'Hapus urutan kolom',
            },
        },
        drawCallback: () => normalizeTemplateTable(pane),
        async ajax(query, callback) {
            request?.abort();
            const current = new AbortController();
            request = current;
            pane.setAttribute('aria-busy', 'true');
            visible(loading, !loaded);
            visible(errorPanel, false);
            visible(wrapper, true);
            const order = query.order[0];
            const applied = {
                ...filters,
                q: query.search?.value.trim(),
                sort: sortFields[order?.column],
                direction: order?.dir,
            };
            setDownloadFilters(null);
            try {
                const { data } = await http.get(url, {
                    params: {
                        ...applied,
                        page: Math.floor(query.start / query.length) + 1,
                        per_page: query.length,
                    },
                    signal: current.signal,
                });
                if (current.signal.aborted) return;
                onResult?.(data.meta);
                setDownloadFilters(applied);
                total.textContent = duration(data.meta.duration_minutes);
                callback({
                    draw: query.draw,
                    data: data.data,
                    recordsTotal: data.meta.total,
                    recordsFiltered: data.meta.total,
                });
                loaded = true;
            } catch (reason) {
                if (current.signal.aborted) return;
                onResult?.(null);
                total.textContent = '—';
                message.textContent =
                    Object.values(apiErrors(reason)).flat()[0] ?? apiMessage(reason);
                callback({ draw: query.draw, data: [], recordsTotal: 0, recordsFiltered: 0 });
                visible(wrapper, false);
                visible(errorPanel, true);
            } finally {
                if (request === current) {
                    visible(loading, false);
                    pane.setAttribute('aria-busy', 'false');
                }
            }
        },
    });
    function update() {
        filters = readFilters();
        table.ajax.reload();
    }
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        update();
    });
    pane.querySelector('[data-report-retry]').addEventListener('click', () => table.ajax.reload());
    return table;
}

const dailySortFields = [
    null,
    'service_date',
    'driver',
    'start_at',
    'end_at',
    'duration_minutes',
    'status',
];

function dailyColumns(detailUrl, showDriver = true, currentRange) {
    const detailColumn = {
        data: 'id',
        orderable: false,
        searchable: false,
        className: 'all',
        render: (id, type) => type === 'display' ? reportDetailLink(detailUrl, id, currentRange?.()) : id,
    };

    return [
        {
            data: 'service_date',
            render: (value, type) => (type === 'display' ? escape(dateLabel(value)) : value),
        },
        ...(showDriver ? [driverColumn] : []),
        ...[['start_at', 'clock_in_location'], ['end_at', 'clock_out_location']].map(([key, location]) => ({
            data: key,
            render: (value, type, row) => {
                if (type !== 'display') return value;
                const name = row[location];
                return reportTime(value, row.service_date) + (name
                    ? `<small class="d-block text-body-secondary">${escape(name)}</small>` : '');
            },
        })),
        durationColumn,
        {
            data: 'status',
            render: (_, type, row) => {
                const [tone, label] = reportStatus(row);
                return type === 'display'
                    ? `<span class="badge bg-label-${tone}">${label}</span>${row.corrected
                        ? '<small class="d-block text-body-secondary mt-1">Dikoreksi</small>' : ''}`
                    : label;
            },
        },
        {
            data: null,
            orderable: false,
            searchable: false,
            render: (row) => row.clock_out_by
                ? `${escape(row.clock_out_by)}<small class="d-block text-body-secondary">${escape(roleLabel[row.clock_out_role])}</small>`
                : row.status === 'completed' ? 'Koreksi admin' : '—',
        },
        detailColumn,
    ];
}

function dateFilters(pane, initial = new URLSearchParams()) {
    const from = pane.querySelector('input[name="date_from"]');
    const to = pane.querySelector('input[name="date_to"]');
    from.value = initial.get('date_from') ?? from.defaultValue;
    to.value = initial.get('date_to') ?? to.defaultValue;
    if (!from.value || !to.value || to.value < from.value) {
        from.value = from.defaultValue;
        to.value = to.defaultValue;
    }
    to.min = from.value;
    from.addEventListener('change', () => {
        to.min = from.value;
        if (to.value && to.value < from.value) to.value = from.value;
    });
    return () => ({ date_from: from.value, date_to: to.value });
}

function setReportRange(url, { date_from, date_to }) {
    url.searchParams.set('date_from', date_from);
    url.searchParams.set('date_to', date_to);
}

function reportDetailLink(template, id, range) {
    const url = new URL(template.replace('__id__', encodeURIComponent(id)));
    if (range) setReportRange(url, range);
    return `<a class="btn btn-sm btn-label-primary" href="${escape(url.href)}">Detail</a>`;
}

export function initializeAttendanceReport() {
    const root = document.getElementById('admin-attendance-report');
    const monthly = root.dataset.period === 'monthly';
    const initial = new URLSearchParams(window.location.search);
    let currentRange;
    const columns = monthly ? [
        driverColumn,
        { data: 'work_days' },
        {
            data: 'open_days',
            render: (value, type) => type === 'display' && value > 0
                ? `<span class="badge bg-label-warning">${number.format(value)}</span>` : value,
        },
        durationColumn,
        {
            data: 'driver.id',
            orderable: false,
            searchable: false,
            className: 'all',
            render: (id, type) => type === 'display' ? reportDetailLink(root.dataset.detailUrl, id, currentRange) : id,
        },
    ] : dailyColumns(root.dataset.detailUrl);

    setupReportTable(
        root,
        root.dataset.url,
        columns,
        monthly ? [null, 'driver', 'work_days', 'open_days', 'duration_minutes'] : dailySortFields,
        dateFilters(root, initial),
        [1, monthly ? 'asc' : 'desc'],
        (meta) => {
            currentRange = meta;
            if (!monthly) {
                root.querySelector('[data-report-open]').textContent = `${meta ? number.format(meta.open_days) : '—'} sesi terbuka`;
                root.querySelector('[data-report-closed]').textContent = `${meta ? number.format(meta.completed_sessions) : '—'} sesi selesai`;
            }
            if (!meta) return;
            const url = new URL(window.location.href);
            setReportRange(url, meta);
            window.history.replaceState(window.history.state, '', url);
        },
    );
}

export function initializeMonthlyReportDetail() {
    const root = document.getElementById('admin-attendance-report-monthly-detail');
    const back = root.querySelector('[data-report-back]');
    const range = root.querySelector('[data-report-range]');
    const workDays = root.querySelector('[data-report-work-days]');
    const completed = root.querySelector('[data-report-completed]');
    const openDays = root.querySelector('[data-report-open-days]');
    const breakdown = root.querySelector('[data-report-breakdown]');
    const months = root.querySelector('[data-report-months]');
    const initial = new URLSearchParams(window.location.search);
    let currentRange;

    setupReportTable(
        root,
        root.dataset.url,
        dailyColumns(root.dataset.detailUrl, false, () => currentRange),
        dailySortFields.filter((key) => key !== 'driver'),
        dateFilters(root, initial),
        [1, 'desc'],
        (meta) => {
            currentRange = meta;
            workDays.textContent = meta ? number.format(meta.work_days) : '—';
            completed.textContent = meta ? number.format(meta.completed_sessions) : '—';
            openDays.textContent = meta ? number.format(meta.open_days) : '—';
            range.textContent = meta ? `${dateLabel(meta.date_from)} – ${dateLabel(meta.date_to)}` : '';
            visible(breakdown, Boolean(meta?.months.length));
            months.innerHTML = (meta?.months ?? []).map((month) => `
                <tr>
                    <th scope="row">${escape(monthFormat.format(new Date(`${month.month}-01T00:00:00+07:00`)))}</th>
                    <td>${number.format(month.work_days)}</td><td>${number.format(month.completed_sessions)}</td>
                    <td>${number.format(month.open_days)}</td><td class="fw-medium">${duration(month.duration_minutes)}</td>
                </tr>`).join('');
            if (!meta) return;
            const url = new URL(window.location.href);
            const backUrl = new URL(back.href);
            setReportRange(url, meta);
            setReportRange(backUrl, meta);
            window.history.replaceState(window.history.state, '', url);
            back.href = backUrl.href;
        },
        false,
    );
}

const emptyDetail = (message) => `<p class="text-body-secondary mb-0">${message}</p>`;
const nameRole = (actor) => actor ? `${actor.name} · ${roleLabel[actor.role] ?? 'Admin'}` : '';
const reportMeters = (value) => value == null ? '—' : `${number.format(value)} m`;
const sourceLabel = (source) => source === 'master' ? 'Master Lokasi' : 'GPS perangkat';

function assignmentTimeline(assignments, day, canViewEvidence = false) {
    if (!assignments.length) return emptyDetail('Drive In Pulang belum dicatat.');
    return `<ul class="timeline mb-0">${assignments.map((assignment, index) => {
        const title = index ? 'Perubahan pilihan pulang' : 'Drive In Pulang';
        const fix = canViewEvidence ? assignment.evidence : null;
        const gpsBlock = fix
            ? `<div class="small text-body-secondary mt-1">${sourceLabel(assignment.source)}${
                  fix.accuracy_meters == null ? '' : ` · ±${reportMeters(fix.accuracy_meters)}`
              }</div>
               <div class="small text-body-secondary">${coordinatesLabel(fix)}</div>
               <button type="button" class="btn btn-sm btn-text-primary px-0 d-none" hidden data-map-point="${escape(assignment.id)}" aria-label="Lihat ${title} di peta">
                   <i class="icon-base ti tabler-map-pin icon-16px me-1" aria-hidden="true"></i>Lihat di peta
               </button>`
            : '';
        return `
        <li class="timeline-item timeline-item-transparent ${index === assignments.length - 1 ? 'border-transparent pb-0' : ''}">
            <span class="timeline-point timeline-point-${assignment.superseded_at ? 'secondary' : 'primary'}"></span>
            <div class="timeline-event">
                <div class="timeline-header border-bottom mb-2">
                    <h6 class="mb-0">${title}</h6>
                    <small class="text-body-secondary">${reportTime(assignment.selected_at, day, true)} WIB</small>
                </div>
                <div class="fw-medium">${escape(assignment.destination)} · ${escape(assignment.recipient || '—')}</div>
                <div>${escape([assignment.vehicle, assignment.plate_number].filter(Boolean).join(' · ') || '—')}</div>
                <small class="text-body-secondary d-block">Dipilih oleh ${escape(assignment.selected_by)}</small>
                ${gpsBlock}
            </div>
        </li>`;
    }).join('')}</ul>`;
}

function revisionTable(revisions, day) {
    if (!revisions.length) return `<div class="card-body pt-0">${emptyDetail('Belum ada koreksi jam.')}</div>`;
    const revisionTimes = (times) => `Masuk ${reportTime(times.start_at, day)}<br>Pulang ${reportTime(times.end_at, day)}`;
    return `<div class="table-responsive"><table class="table mb-0 align-top">
        <thead class="border-top"><tr><th scope="col">Dikoreksi oleh</th><th scope="col">Sebelum (WIB)</th><th scope="col">Sesudah (WIB)</th><th scope="col">Alasan</th></tr></thead>
        <tbody>${revisions.map((revision) => `<tr>
            <td>${escape(revision.actor)}<small class="d-block text-body-secondary">${reportTime(revision.revised_at, day, true)} WIB</small></td>
            <td>${revisionTimes(revision.before)}</td><td>${revisionTimes(revision.after)}</td>
            <td>${escape(revision.reason)}</td>
        </tr>`).join('')}</tbody>
    </table></div>`;
}

export async function initializeAttendanceReportDetail(loadMapLibrary) {
    const root = document.getElementById('admin-attendance-report-detail');
    const field = (key) => root.querySelector(`[data-report-detail-value="${key}"]`);
    const back = root.querySelector('[data-report-back]');
    const backUrl = new URL(back.href);
    const detailRange = new URLSearchParams(window.location.search);
    const previous = document.referrer ? new URL(document.referrer) : null;
    if (previous?.origin === backUrl.origin && previous.pathname === backUrl.pathname) {
        back.href = previous.href;
    } else if (detailRange.has('date_from') && detailRange.has('date_to')) {
        setReportRange(backUrl, Object.fromEntries(detailRange));
        back.href = backUrl.href;
    }

    function state(value) {
        root.querySelectorAll('[data-report-detail-state]').forEach((element) => {
            visible(element, element.dataset.reportDetailState === value);
        });
    }

    async function load() {
        root.setAttribute('aria-busy', 'true');
        state('loading');
        try {
            const { data: response } = await http.get(root.dataset.url);
            const report = response.data;
            const day = report.service_date;
            const [tone, status] = reportStatus(report);
            const { clock_in: clockIn, clock_out: clockOut } = report.events;
            const waiting = report.assignments.find((assignment) => !assignment.superseded_at);
            const manualClose = !clockOut && report.status === 'completed';
            const closure = nameRole(clockOut?.actor) ||
                (manualClose ? (report.revisions.findLast((revision) => !revision.before.end_at && revision.after.end_at)?.actor ?? 'Admin') + ' · Koreksi admin' : '');
            field('driver').textContent = report.driver.name;
            field('nik').textContent = report.driver.nik;
            field('date').dateTime = day;
            field('date').textContent = dateLabel(day);
            field('status').className = `badge bg-label-${tone}`;
            field('status').textContent = status;
            field('start').innerHTML = reportTime(report.start_at, day);
            field('end').innerHTML = reportTime(report.end_at, day);
            field('duration').textContent = duration(report.duration_minutes);
            field('start-context').textContent = clockIn?.location ?? 'Lokasi belum tercatat';
            field('end-context').textContent = [clockOut?.location, closure].filter(Boolean).join(' · ') ||
                (waiting ? waiting.recipient : 'Belum Clock Out');
            field('duration-context').textContent = report.recorded.duration_minutes !== null &&
                report.recorded.duration_minutes !== report.duration_minutes
                ? `Durasi asli ${duration(report.recorded.duration_minutes)}` : '';

            const actions = [
                { title: 'Clock In', event: clockIn, time: report.start_at, actor: nameRole(clockIn?.actor) },
                { title: 'Clock Out', event: clockOut, time: report.end_at, actor: closure },
            ];
            field('events').innerHTML = actions.map(({ title, event, time, actor }) => `<tr>
                <th scope="row">${title}</th>
                <td>${reportTime(event?.recorded_at, day, true)}${event?.offline ? '<span class="badge bg-label-warning mt-1 d-table">Offline</span>' : ''}</td>
                <td>${reportTime(time, day, true)}</td><td>${escape(event?.location || '—')}</td>
                <td>${escape(actor || '—')}</td>
                <td>${reportTime(event?.received_at, day, true)}</td>
            </tr>`).join('');
            field('assignments').innerHTML = assignmentTimeline(
                report.assignments,
                day,
                report.can_view_location_evidence,
            );
            field('revisions').innerHTML = revisionTable(report.revisions, day);

            const locationEntries = report.can_view_location_evidence
                ? [
                      ...(clockIn?.evidence
                          ? [{
                                id: clockIn.id,
                                title: 'Clock In',
                                source: clockIn.source,
                                recorded_at: clockIn.recorded_at,
                                context: `${clockIn.location} · ${clockIn.actor.name}`,
                                evidence: clockIn.evidence,
                            }]
                          : []),
                      ...report.assignments
                          .map((assignment, index) =>
                              assignment.evidence
                                  ? {
                                        id: assignment.id,
                                        title: index ? 'Perubahan pilihan pulang' : 'Drive In Pulang',
                                        source: assignment.source ?? 'gps',
                                        recorded_at: assignment.selected_at,
                                        context: [
                                            assignment.selected_by,
                                            `${assignment.destination} · ${assignment.recipient || '—'}`,
                                            [assignment.vehicle, assignment.plate_number]
                                                .filter(Boolean)
                                                .join(' · '),
                                        ]
                                            .filter(Boolean)
                                            .join(' · '),
                                        evidence: assignment.evidence,
                                    }
                                  : null,
                          )
                          .filter(Boolean),
                      ...(clockOut?.evidence
                          ? [{
                                id: clockOut.id,
                                title: 'Clock Out',
                                source: clockOut.source,
                                recorded_at: clockOut.recorded_at,
                                context: `${clockOut.location} · ${clockOut.actor.name}`,
                                evidence: clockOut.evidence,
                            }]
                          : []),
                  ].sort((a, b) => String(a.recorded_at).localeCompare(String(b.recorded_at)))
                : [];
            if (field('evidence')) {
                field('evidence').innerHTML = locationEntries.length
                    ? locationEntries
                          .map((entry) => {
                              const fix = entry.evidence;
                              return `<tr><th scope="row">${entry.title}</th><td>${sourceLabel(entry.source)}</td>
                        <td><button type="button" class="btn btn-sm btn-label-primary d-none" hidden data-map-point="${escape(entry.id)}" aria-label="Tampilkan ${entry.title} di peta"><i class="icon-base ti tabler-map-pin me-1" aria-hidden="true"></i>Lihat</button> ${coordinatesLabel(fix)}</td>
                        <td>${reportMeters(fix.accuracy_meters)}</td><td>${reportMeters(fix.distance_meters)}</td><td>${reportMeters(fix.radius_meters)}</td>
                        <td>${reportTime(fix.captured_at, day, true)}</td></tr>`;
                          })
                          .join('')
                    : '<tr><td colspan="7" class="text-center text-body-secondary">Belum ada koordinat tercatat.</td></tr>';
            }

            state('ready');
            if (root.querySelector('[data-attendance-map-panel]')) {
                initializeAttendanceMap(
                    root,
                    locationEntries.map((entry) => ({
                        ...entry.evidence,
                        id: entry.id,
                        title: entry.title,
                        time: `${preciseClock.format(new Date(entry.recorded_at)).replaceAll('.', ':')} WIB`,
                        context: entry.context,
                        evidence:
                            entry.evidence.accuracy_meters == null
                                ? sourceLabel(entry.source)
                                : `Akurasi GPS ±${reportMeters(entry.evidence.accuracy_meters)}`,
                    })),
                    loadMapLibrary,
                );
            }
        } catch (reason) {
            root.querySelector('[data-report-detail-error]').textContent = apiMessage(reason);
            state(reason?.response?.status === 404 ? 'empty' : 'error');
        } finally {
            root.setAttribute('aria-busy', 'false');
        }
    }

    root.querySelector('[data-report-detail-retry]').addEventListener('click', () => void load());
    await load();
}

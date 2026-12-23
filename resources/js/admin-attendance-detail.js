import { http, apiMessage } from './services/http';
import { initializeAttendanceCorrection } from './admin-attendance-correction';
import { escapeTableText as escape } from './admin-datatables';
import { coordinatesLabel, initializeAttendanceMap } from './admin-attendance-map';

const timezone = 'Asia/Jakarta';
const date = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeZone: timezone });
const dateTime = new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: timezone,
});
const eventTime = new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'medium',
    timeZone: timezone,
});
const timeLabel = (value) =>
    value ? `${dateTime.format(new Date(value)).replace('.', ':')} WIB` : '—';
const durationLabel = (minutes) =>
    minutes === null ? '—' : `${Math.floor(minutes / 60)} jam ${minutes % 60} menit`;

const eventTypes = {
    clock_in: ['Clock In', 'primary'],
    drive_in: ['Drive In Pulang', 'info'],
    return_reassigned: ['Perubahan pilihan pulang', 'warning'],
    clock_out: ['Clock Out', 'success'],
    correction: ['Koreksi jam', 'secondary'],
};
const roles = { driver: 'Driver', user: 'User', security: 'Security' };
const eventTimeLabel = (timestamp) =>
    timestamp ? `${eventTime.format(new Date(timestamp)).replaceAll('.', ':')} WIB` : '—';

function selectionDetails(selection) {
    return [
        [selection.destination, selection.clock_out_by].filter(Boolean).join(' · '),
        [selection.vehicle, selection.plate_number].filter(Boolean).join(' · '),
    ].filter(Boolean);
}

function correctionDetails({ before, after, reason }) {
    const changes = [
        ['Clock In', before.start_at, after.start_at],
        ['Clock Out', before.end_at, after.end_at],
    ].filter(([, previous, next]) => previous !== next);
    return `
        ${changes
            .map(
                ([label, previous, next]) => `
            <p class="small mb-1">${label} ${escape(eventTimeLabel(previous))} → ${escape(eventTimeLabel(next))}</p>
        `,
            )
            .join('')}
        <p class="small mb-0 text-break">${escape(reason)}</p>
    `;
}

export async function initializeAttendanceDetail(loadMapLibrary) {
    const root = document.getElementById('admin-attendance-detail');
    const refresh = root.querySelector('#attendance-detail-refresh');
    let loading = false;
    let disposeMap;
    const correction = initializeAttendanceCorrection(root, {
        reload: load,
        isBusy: () => loading,
        onBusy: (busy) => (refresh.disabled = busy),
    });

    function visible(element, show) {
        element.hidden = !show;
        element.classList.toggle('d-none', !show);
    }

    function state(value) {
        root.querySelectorAll('[data-detail-state]').forEach((element) =>
            visible(element, element.dataset.detailState === value),
        );
    }

    function originalTime(selector, actual, recognized, missingLabel = '') {
        const field = root.querySelector(selector);
        const text =
            actual && actual !== recognized
                ? `Tercatat ${timeLabel(actual)}`
                : !actual && recognized
                  ? missingLabel
                  : '';
        field.textContent = text;
        visible(field, Boolean(text));
    }

    function renderTimeline(timeline) {
        const points = [];
        visible(root.querySelector('[data-timeline-empty]'), !timeline.length);
        root.querySelector('[data-attendance-timeline]').innerHTML = timeline
            .map((entry) => {
                const [title, tone] = eventTypes[entry.type];
                const actor = [entry.actor.name, roles[entry.actor.role]]
                    .filter(Boolean)
                    .join(' · ');
                const time = eventTimeLabel(entry.recorded_at);
                let details = '';
                if (entry.selection) {
                    details += selectionDetails(entry.selection)
                        .map((line) => `<p class="small mb-1">${escape(line)}</p>`)
                        .join('');
                    if (entry.previous_selection) {
                        const previous = selectionDetails(entry.previous_selection).join(' · ');
                        details += `<p class="small text-body-secondary mb-1">Sebelumnya ${escape(previous)}</p>`;
                    }
                }
                if (entry.location) {
                    const location = entry.location;
                    const source = location.source === 'gps' ? 'GPS perangkat' : 'Master lokasi';
                    const evidence =
                        location.accuracy_meters === null
                            ? source
                            : `${source} · ±${location.accuracy_meters.toLocaleString('id-ID')} m`;
                    const selectionContext = entry.selection
                        ? [
                              entry.actor.name,
                              ...selectionDetails(entry.selection),
                              entry.previous_selection
                                  ? `Sebelumnya ${selectionDetails(entry.previous_selection).join(' · ')}`
                                  : null,
                          ]
                              .filter(Boolean)
                              .join(' · ')
                        : [location.name, entry.actor.name].filter(Boolean).join(' · ');
                    points.push({
                        ...location,
                        id: entry.id,
                        title,
                        time,
                        evidence,
                        context: selectionContext,
                    });
                    details += `${
                        location.name
                            ? `<p class="small fw-medium mb-1">${escape(location.name)}</p>`
                            : ''
                    }<p class="small text-body-secondary mb-0">${escape(evidence)}</p>
                    <p class="small text-body-secondary mb-1">${coordinatesLabel(location)}</p>
                    <button class="btn btn-sm btn-text-primary px-0 d-none" type="button" data-map-point="${escape(entry.id)}" aria-label="Lihat ${title} di peta" hidden>
                        <i class="icon-base ti tabler-map-pin icon-16px me-1" aria-hidden="true"></i>Lihat di peta
                    </button>`;
                } else if (entry.correction) {
                    details = correctionDetails(entry.correction);
                }
                return `<li class="timeline-item timeline-item-transparent pb-4">
                <span class="timeline-point timeline-point-${tone}"></span>
                <div class="timeline-event">
                    <div class="timeline-header mb-1">
                        <h6 class="mb-1">${title}</h6>
                        <time datetime="${escape(entry.recorded_at)}" class="small text-body-secondary">${escape(time)}</time>
                    </div>
                    <p class="small text-body-secondary mb-1">${escape(actor)}</p>
                    ${details}
                </div>
            </li>`;
            })
            .join('');
        return points;
    }

    function render(data) {
        const { actual, recognized } = data.times;
        root.querySelector('[data-driver-name]').textContent = data.driver.name;
        root.querySelector('[data-driver-date]').textContent =
            `${data.driver.nik} · ${date.format(new Date(`${data.service_date}T00:00:00+07:00`))}`;
        const badge = root.querySelector('[data-attendance-status]');
        const open = data.status === 'open';
        badge.textContent = open ? 'Belum Clock Out' : 'Selesai';
        badge.className = `badge bg-label-${open ? 'warning' : 'success'}`;
        root.querySelector('[data-clock-in]').textContent = timeLabel(recognized.start_at);
        root.querySelector('[data-clock-out]').textContent = timeLabel(recognized.end_at);
        root.querySelector('[data-work-duration]').textContent = durationLabel(
            recognized.duration_minutes,
        );
        for (const [selector, name] of [
            ['[data-clock-in-location]', data.locations.clock_in],
            ['[data-clock-out-location]', data.locations.clock_out],
        ]) {
            const field = root.querySelector(selector);
            field.textContent = name ?? '';
            visible(field, Boolean(name));
        }
        originalTime('[data-original-in]', actual.start_at, recognized.start_at);
        originalTime('[data-original-out]', actual.end_at, recognized.end_at, 'Ditetapkan admin');
        correction.render(data);
        return renderTimeline(data.timeline);
    }

    async function load() {
        if (loading || correction.isSaving()) return;
        loading = true;
        refresh.disabled = true;
        root.setAttribute('aria-busy', 'true');
        disposeMap?.();
        state('loading');
        try {
            const { data } = await http.get(root.dataset.url);
            const points = render(data.data);
            state('ready');
            disposeMap = initializeAttendanceMap(root, points, loadMapLibrary);
        } catch (error) {
            root.querySelector('#attendance-detail-error').textContent = apiMessage(error);
            state('error');
        } finally {
            loading = false;
            refresh.disabled = false;
            root.setAttribute('aria-busy', 'false');
        }
    }

    refresh.addEventListener('click', load);
    root.querySelector('#attendance-detail-retry').addEventListener('click', load);
    await load();
}

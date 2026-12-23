<script setup lang="ts">
import axios from 'axios';
import { computed, onMounted, onScopeDispose, ref, watch } from 'vue';
import { ArrowDownLeft, ArrowLeft, Clock3, Pencil } from '@lucide/vue';
import { toast } from 'vue-sonner';
import UiMobileAttendanceSync from './UiMobileAttendanceSync.vue';
import UiMobileButton from './UiMobileButton.vue';
import UiMobileField from './UiMobileField.vue';
import UiMobileLink from './UiMobileLink.vue';
import UiMobilePicker from './UiMobilePicker.vue';
import UiMobileState from './UiMobileState.vue';
import UiMobileStatus from './UiMobileStatus.vue';
import { portalTime } from '@/lib/mobile-portal';
import { isAttendanceRetryable } from '@/lib/attendance-sync';
import { GpsReadError, gpsMessages, readGps, type GpsFix } from '@/lib/gps';
import { createUuid } from '@/lib/uuid';
import { apiErrors, apiMessage, http } from '@/services/http';
import { usePendingAttendance } from '@/composables/usePendingAttendance';
import type { ApiResponse } from '@/types/api';

type Destination = 'AST' | 'MESS';

interface ReturnAssignment {
    id: string;
    destination_type: Destination;
    passenger_id: string | null;
    vehicle_id: string;
    recipient_name: string;
    plate_number: string;
    vehicle_model: string;
    drive_in_at: string;
}

interface ReturnStatus {
    profile_configured: boolean;
    session_id: string | null;
    assignment: ReturnAssignment | null;
    default_destination: Destination | null;
    default_passenger_id: string | null;
    security_available: boolean;
    passengers: { id: string; name: string; preferred: boolean }[];
    vehicles: {
        id: string;
        plate_number: string;
        brand: string;
        model: string;
        available: boolean;
        preferred: boolean;
    }[];
}

interface ReturnSelection extends GpsFix {
    work_session_id: string;
    expected_assignment_id?: string;
    destination_type: Destination;
    passenger_id: string | null;
    vehicle_id: string;
    idempotency_key: string;
}

const endpoint = '/portal/drive-in-return';
const status = ref<ReturnStatus | null>(null);
const loading = ref(true);
const loadError = ref('');
const readingGps = ref(false);
const saving = ref(false);
const editing = ref(false);
const saveError = ref('');
const fieldErrors = ref<Record<string, string[]>>({});
const sync = usePendingAttendance<ReturnSelection>('drive-in-return');
const { pending } = sync;
const request = new AbortController();
const destination = ref('');
const passengerId = ref('');
const vehicleId = ref('');
let loadVersion = 0;
const heading = ref<HTMLElement | null>(null);
const assignment = computed(() => status.value?.assignment);
const busy = computed(() => readingGps.value || saving.value);
const controlsLocked = computed(() => busy.value || pending.value !== null);
const destinations = [
    { value: 'AST', label: 'AST' },
    { value: 'MESS', label: 'MESS' },
];
const passengers = computed(() =>
    (status.value?.passengers ?? []).map((passenger) => ({
        value: passenger.id,
        label: passenger.name,
        preferred: passenger.preferred,
    })),
);
const vehicles = computed(() =>
    (status.value?.vehicles ?? []).map((vehicle) => ({
        value: vehicle.id,
        label: `${vehicle.model} · ${vehicle.plate_number}`,
        description: vehicle.available ? vehicle.brand : 'Sedang digunakan',
        preferred: vehicle.preferred,
        disabled: !vehicle.available,
    })),
);
const hasAvailableVehicle = computed(() => vehicles.value.some((vehicle) => !vehicle.disabled));
const destinationError = computed(() => {
    if (destination.value === 'AST' && !status.value?.security_available) {
        return 'Akun Security belum tersedia. Hubungi admin.';
    }
    return fieldErrors.value.destination_type?.[0];
});
const hasChanges = computed(() => {
    const current = assignment.value;
    return (
        !current ||
        destination.value !== current.destination_type ||
        (destination.value === 'MESS' ? passengerId.value : null) !== current.passenger_id ||
        vehicleId.value !== current.vehicle_id
    );
});
const canSubmit = computed(
    () =>
        hasChanges.value &&
        vehicles.value.some((vehicle) => vehicle.value === vehicleId.value && !vehicle.disabled) &&
        (destination.value === 'AST'
            ? status.value?.security_available === true
            : destination.value === 'MESS' &&
              passengers.value.some((passenger) => passenger.value === passengerId.value)),
);

function defaultPassenger(): string {
    return status.value?.default_passenger_id ?? '';
}

watch(
    destination,
    (value) => {
        fieldErrors.value.destination_type = [];
        passengerId.value = value === 'MESS' ? defaultPassenger() : '';
    },
    { flush: 'sync' },
);
watch(passengerId, () => (fieldErrors.value.passenger_id = []));
watch(vehicleId, () => (fieldErrors.value.vehicle_id = []));
watch(editing, () => heading.value?.focus({ preventScroll: true }), { flush: 'post' });

function startEditing(): void {
    const current = assignment.value;
    if (!current || controlsLocked.value) return;
    fieldErrors.value = {};
    saveError.value = '';
    destination.value = current.destination_type;
    passengerId.value = current.passenger_id ?? '';
    vehicleId.value = current.vehicle_id;
    editing.value = true;
}

async function load(): Promise<void> {
    const version = ++loadVersion;
    loading.value = true;
    loadError.value = '';
    try {
        const response = await http.get<ApiResponse<ReturnStatus>>(endpoint, {
            signal: request.signal,
        });
        if (request.signal.aborted || version !== loadVersion) return;

        const previousSession = status.value?.session_id;
        status.value = response.data.data;
        if (previousSession !== status.value.session_id) {
            destination.value = status.value.default_destination ?? '';
            passengerId.value = destination.value === 'MESS' ? defaultPassenger() : '';
            vehicleId.value =
                vehicles.value.find((vehicle) => vehicle.preferred && !vehicle.disabled)?.value ??
                '';
        } else if (
            vehicleId.value &&
            !vehicles.value.some(({ value, disabled }) => value === vehicleId.value && !disabled)
        ) {
            vehicleId.value = '';
        }
        if (
            destination.value === 'MESS' &&
            !passengers.value.some(({ value }) => value === passengerId.value)
        ) {
            passengerId.value = defaultPassenger();
        }
    } catch (error) {
        if (!request.signal.aborted && version === loadVersion) loadError.value = apiMessage(error);
    } finally {
        if (!request.signal.aborted && version === loadVersion) loading.value = false;
    }
}

async function submit(): Promise<void> {
    if (busy.value) return;
    let attempt = sync.restore();
    const sessionId = status.value?.session_id;
    if (!attempt) {
        if (loading.value || (assignment.value && !editing.value) || !sessionId || !canSubmit.value)
            return;
        if (destination.value !== 'AST' && destination.value !== 'MESS') return;

        readingGps.value = true;
        saveError.value = '';
        fieldErrors.value = {};
        let fix: GpsFix;
        try {
            fix = await readGps(window.isSecureContext, navigator.geolocation, request.signal);
        } catch (error) {
            if (request.signal.aborted) return;
            const kind = error instanceof GpsReadError ? error.kind : 'unavailable';
            if (kind === 'cancelled') return;
            const info = gpsMessages[kind];
            saveError.value = info.message;
            toast.error(info.title, { description: info.message, id: 'drive-in-return' });
            return;
        } finally {
            if (!request.signal.aborted) readingGps.value = false;
        }

        if (request.signal.aborted) return;
        attempt = sync.keep({
            work_session_id: sessionId,
            ...(assignment.value ? { expected_assignment_id: assignment.value.id } : {}),
            destination_type: destination.value,
            passenger_id: destination.value === 'MESS' ? passengerId.value : null,
            vehicle_id: vehicleId.value,
            ...fix,
            idempotency_key: createUuid(),
        });
    }

    saving.value = true;
    saveError.value = '';
    fieldErrors.value = {};
    const method = attempt.expected_assignment_id ? 'patch' : 'post';
    let refresh = false;
    try {
        if (!navigator.onLine) return;
        await http.get('/auth/csrf-cookie', { signal: request.signal });
        await http.request<ApiResponse<ReturnAssignment>>({
            url: endpoint,
            method,
            data: attempt,
            signal: request.signal,
            headers: sync.headers,
        });
        if (request.signal.aborted) return;

        sync.clear(attempt);
        editing.value = false;
        refresh = true;
        toast.success(
            method === 'patch' ? 'Pilihan pulang diperbarui.' : 'Drive In Pulang tercatat.',
            { id: 'drive-in-return' },
        );
    } catch (error) {
        if (request.signal.aborted) return;
        const code = axios.isAxiosError(error) ? error.response?.status : undefined;
        fieldErrors.value = apiErrors(error);
        const retryable = isAttendanceRetryable(code);
        if (!retryable) sync.clear(attempt);
        if (!Object.keys(fieldErrors.value).length || !status.value?.session_id) {
            saveError.value =
                !code && retryable
                    ? 'Koneksi terputus.'
                    : (Object.values(fieldErrors.value).flat()[0] ?? apiMessage(error));
            if (!retryable) toast.error(saveError.value, { id: 'drive-in-return' });
        }
        if (code === 409) {
            editing.value = false;
            refresh = true;
        }
        refresh ||= !status.value && !retryable;
    } finally {
        if (!request.signal.aborted) {
            sync.restore();
            saving.value = false;
        }
    }
    if (refresh && !request.signal.aborted) await load();
}

function reconnect(): void {
    if (sync.restore()) void submit();
    else void load();
}

onMounted(() => {
    void load();
    window.addEventListener('online', reconnect);
});
onScopeDispose(() => {
    request.abort();
    window.removeEventListener('online', reconnect);
});
</script>

<template>
    <UiMobileAttendanceSync
        v-if="pending"
        action="Drive In Pulang"
        :sending="saving"
        :message="saveError"
        @retry="submit"
    />
    <UiMobileState v-else-if="loading" state="loading" />
    <UiMobileState
        v-else-if="loadError"
        state="error"
        title="Layanan belum dapat dimuat"
        :description="loadError"
        @retry="load"
    />
    <UiMobileState
        v-else-if="!status?.profile_configured"
        state="empty"
        title="Profil Driver belum diatur"
        description="Hubungi admin."
    />
    <section
        v-else-if="!status.session_id"
        class="ui-mobile-panel ui-mobile-empty-card"
        aria-labelledby="driver-return-locked-title"
    >
        <div class="ui-mobile-driver-cta-head">
            <span class="ui-mobile-phase-icon" aria-hidden="true">
                <Clock3 :size="20" />
            </span>
            <h1 id="driver-return-locked-title">Clock In terlebih dahulu</h1>
        </div>
        <UiMobileLink :to="{ name: 'driver-live-home' }" class="ui-mobile-action">
            <ArrowLeft :size="18" aria-hidden="true" />Ke Beranda
        </UiMobileLink>
    </section>
    <section
        v-else
        class="ui-mobile-panel ui-mobile-departure-section"
        aria-labelledby="driver-return-title"
    >
        <div class="ui-mobile-work-heading">
            <h1 id="driver-return-title" ref="heading" tabindex="-1">Drive In Pulang</h1>
            <UiMobileStatus v-if="assignment" tone="warning">Menunggu Clock Out</UiMobileStatus>
        </div>
        <template v-if="assignment && !editing">
            <dl class="ui-mobile-work-times">
                <div>
                    <dt>Tujuan</dt>
                    <dd>
                        <strong>{{ assignment.destination_type }}</strong>
                    </dd>
                </div>
                <div>
                    <dt>Clock Out oleh</dt>
                    <dd>
                        <strong>{{ assignment.recipient_name }}</strong>
                    </dd>
                </div>
                <div>
                    <dt>Kendaraan</dt>
                    <dd>
                        <strong>{{ assignment.vehicle_model }}</strong><span>{{
                            assignment.plate_number
                        }}</span>
                    </dd>
                </div>
                <div>
                    <dt>Jam Drive In</dt>
                    <dd>
                        <strong>{{ portalTime(assignment.drive_in_at) }}</strong>
                    </dd>
                </div>
            </dl>
            <UiMobileButton variant="secondary" @click="startEditing">
                <Pencil :size="18" aria-hidden="true" />Ubah pilihan
            </UiMobileButton>
        </template>
        <form v-else class="ui-mobile-form" :aria-busy="busy" @submit.prevent="submit">
            <UiMobilePicker
                v-model="destination"
                label="Tujuan"
                placeholder="Pilih AST atau MESS"
                :options="destinations"
                :searchable="false"
                :disabled="controlsLocked"
                :error="destinationError"
            />
            <UiMobileField
                v-if="destination === 'AST'"
                label="Clock Out oleh"
                model-value="Security"
                disabled
            />
            <UiMobilePicker
                v-else-if="destination === 'MESS'"
                v-model="passengerId"
                label="User"
                :placeholder="passengers.length ? 'Pilih User' : 'Belum ada User'"
                :options="passengers"
                :disabled="controlsLocked || !passengers.length"
                :error="fieldErrors.passenger_id?.[0]"
            />
            <UiMobilePicker
                v-model="vehicleId"
                label="Kendaraan"
                :placeholder="hasAvailableVehicle ? 'Pilih kendaraan' : 'Kendaraan tidak tersedia'"
                :options="vehicles"
                :disabled="controlsLocked || !vehicles.length"
                search-placeholder="Cari model atau plat"
                :error="fieldErrors.vehicle_id?.[0]"
            />
            <p
                v-if="saveError"
                class="ui-mobile-field-message ui-mobile-field-message--danger"
                role="alert"
            >
                {{ saveError }}
            </p>
            <div :class="{ 'ui-mobile-button-pair': editing }">
                <UiMobileButton
                    v-if="editing"
                    variant="secondary"
                    :disabled="controlsLocked"
                    @click="editing = false"
                >
                    Batal
                </UiMobileButton>
                <UiMobileButton type="submit" :disabled="!canSubmit || busy" :loading="busy">
                    {{
                        readingGps
                            ? 'Membaca lokasi…'
                            : saving
                              ? 'Menyimpan…'
                              : editing
                                ? 'Simpan perubahan'
                                : 'Mulai Drive In'
                    }}
                    <ArrowDownLeft v-if="!busy && !editing" :size="18" aria-hidden="true" />
                </UiMobileButton>
            </div>
        </form>
    </section>
</template>

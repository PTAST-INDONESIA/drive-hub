<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { ArrowLeft, ArrowRight, Check, Car, ChevronRight } from '@lucide/vue';
import { toast } from 'vue-sonner';
import UiMobileButton from '@/components/app/UiMobileButton.vue';
import UiMobileField from '@/components/app/UiMobileField.vue';
import UiMobileLink from '@/components/app/UiMobileLink.vue';
import UiMobilePicker from '@/components/app/UiMobilePicker.vue';
import UiMobileSheet from '@/components/app/UiMobileSheet.vue';
import UiMobileState from '@/components/app/UiMobileState.vue';
import UiMobileStatus from '@/components/app/UiMobileStatus.vue';
import { uiMobileDriverDays } from '@/mocks/ui-mobile';
import { uiMobileLocationExamples } from '@/mocks/ui-mobile-attendance';
import type { UiMobileDepartureCompletion } from '@/mocks/ui-mobile-departure';
import { useUiMobileStore } from '@/stores/ui-mobile';
import { uiMobileHistoryStateExamples } from '@/composables/useUiMobileHistoryRequest';

const preview = useUiMobileStore();
const departure = computed(() => preview.departureToday(undefined, Date.now()));
const returning = computed(() => preview.returnToday(undefined, Date.now()));
const canPreviewClockOut = computed(
    () =>
        returning.value?.droppedAt != null ||
        (!departure.value && !returning.value && !preview.clockInToday(Date.now())),
);
const clockOutExamples = [
    { key: 'ast-2', label: 'Absen Pulang di AST 2' },
    { key: 'mess', label: 'Absen Pulang di MESS' },
    { key: 'di-luar-radius', label: 'Di luar radius' },
];
const sheet = ref(false);
const nik = ref('');
const note = ref('');
const fieldError = ref('');
const passenger = ref('andreas');
const appliedPassenger = ref(passenger.value);
const appliedNote = ref('');
const dataState = ref<'ready' | 'loading' | 'empty' | 'error' | 'offline'>('ready');
const states = [
    { value: 'ready', label: 'Terisi' },
    { value: 'loading', label: 'Memuat' },
    { value: 'empty', label: 'Kosong' },
    { value: 'error', label: 'Gagal' },
    { value: 'offline', label: 'Offline' },
] as const;
const passengers = [
    { value: 'andreas', label: 'Andreas', time: '06.00', preferred: true },
    { value: 'omura', label: 'Omura', time: '06.00' },
    { value: 'suzuki', label: 'Suzuki', time: '06.15' },
];
const options = passengers.map((item) => ({
    ...item,
    description: `AST · Jemput ${item.time}`,
}));
const summary = computed(
    () => passengers.find((item) => item.value === appliedPassenger.value) ?? passengers[0]!,
);
async function apply(event: SubmitEvent): Promise<void> {
    if (!nik.value.trim()) {
        const input = (event.currentTarget as HTMLFormElement).querySelector<HTMLInputElement>(
            'input[name="nik"]',
        );
        fieldError.value = 'Isi NIK terlebih dahulu.';
        await nextTick();
        input?.focus();
        return;
    }
    fieldError.value = '';
    appliedPassenger.value = passenger.value;
    appliedNote.value = note.value.trim();
    dataState.value = 'ready';
    toast.success('Ringkasan diperbarui.');
}
function retry(): void {
    dataState.value = 'ready';
    toast.success('Data dimuat.');
}

function resolveDeparture(kind: UiMobileDepartureCompletion): void {
    if (!preview.completeDeparture(kind)) return;
    toast.success(kind === 'boarding' ? 'Konfirmasi naik tercatat.' : 'Pengecualian disahkan.');
}

function resolveReturn(): void {
    const userId = returning.value?.userId;
    if (userId && preview.confirmDropoff(userId)) toast.success('Konfirmasi turun tercatat.');
}
</script>

<template>
    <section class="ui-mobile-standard ui-mobile-components">
        <UiMobileLink :to="{ name: 'ui-mobile-entry' }" class="ui-mobile-back"
            ><ArrowLeft :size="18" aria-hidden="true" />Halaman masuk</UiMobileLink
        >
        <h1>Komponen</h1>

        <section class="ui-mobile-component-section" aria-labelledby="components-drive-in">
            <h2 id="components-drive-in">Layanan Driver</h2>
            <ul class="ui-mobile-driver-preview-list">
                <li>
                    <UiMobileLink
                        :to="{
                            name: 'ui-mobile-driver-service',
                            query: { hari: 'siap-berangkat' },
                        }"
                    >
                        {{ departure ? 'Lihat progres Berangkat' : 'Drive In Berangkat'
                        }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
                <li v-if="!departure || departure.completion">
                    <UiMobileLink
                        :to="{ name: 'ui-mobile-driver-service', query: { hari: 'siap-pulang' } }"
                    >
                        {{ returning ? 'Lihat progres Pulang' : 'Drive In Pulang'
                        }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
            <div v-if="departure && !departure.completion" class="ui-mobile-preview-actions">
                <UiMobileButton variant="secondary" @click="resolveDeparture('boarding')"
                    >Konfirmasi naik (User)</UiMobileButton
                >
                <UiMobileButton variant="quiet" @click="resolveDeparture('exception')"
                    >Sahkan pengecualian (GA/IT)</UiMobileButton
                >
            </div>
            <p v-else-if="departure?.completion" class="ui-mobile-early-copy" role="status">
                {{
                    departure.completion.kind === 'boarding'
                        ? 'User sudah konfirmasi naik.'
                        : 'Pengecualian disahkan. Konfirmasi User belum ada.'
                }}
            </p>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-user">
            <h2 id="components-user">Layanan User</h2>
            <ul class="ui-mobile-driver-preview-list">
                <li>
                    <UiMobileLink :to="{ name: 'ui-mobile-user' }">
                        Buka Beranda User<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
        </section>

        <section
            v-if="returning || canPreviewClockOut"
            class="ui-mobile-component-section"
            aria-labelledby="components-clock-out"
        >
            <h2 id="components-clock-out">Lokasi Absen Pulang</h2>
            <UiMobileButton
                v-if="returning?.droppedAt === null"
                variant="secondary"
                @click="resolveReturn"
                >Konfirmasi turun (User)</UiMobileButton
            >
            <ul v-else-if="canPreviewClockOut" class="ui-mobile-driver-preview-list">
                <li v-for="example in clockOutExamples" :key="example.key">
                    <UiMobileLink
                        :to="{
                            name: 'ui-mobile-driver',
                            query: { hari: 'siap-absen-pulang', lokasi: example.key },
                        }"
                    >
                        {{ example.label }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-clock-in">
            <h2 id="components-clock-in">Lokasi Absen Masuk</h2>
            <ul class="ui-mobile-driver-preview-list">
                <li>
                    <UiMobileLink
                        :to="{
                            name: 'ui-mobile-driver',
                            query: { hari: 'belum-absen', lokasi: 'ast', waktu: 'awal' },
                        }"
                    >
                        Absen Lebih Awal<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
                <li v-for="example in uiMobileLocationExamples" :key="example.key">
                    <UiMobileLink
                        :to="{
                            name: 'ui-mobile-driver',
                            query: { hari: 'belum-absen', lokasi: example.key },
                        }"
                    >
                        {{ example.label }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-driver-home">
            <h2 id="components-driver-home">Kondisi Beranda Driver</h2>
            <ul class="ui-mobile-driver-preview-list">
                <li v-for="day in uiMobileDriverDays" :key="day.key">
                    <UiMobileLink :to="{ name: 'ui-mobile-driver', query: { hari: day.key } }">
                        {{ day.label }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-actions">
            <h2 id="components-actions">Aksi</h2>
            <UiMobileButton @click="sheet = true"
                >Buka ringkasan<ArrowRight :size="18" aria-hidden="true"
            /></UiMobileButton>
            <div class="ui-mobile-button-pair">
                <UiMobileButton variant="secondary" @click="toast('Ini tampilan notifikasi.')"
                    >Notifikasi</UiMobileButton
                ><UiMobileButton variant="quiet" disabled>Belum tersedia</UiMobileButton>
            </div>
            <UiMobileButton loading>Memproses</UiMobileButton>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-fields">
            <h2 id="components-fields">Isian</h2>
            <form class="ui-mobile-form" novalidate @submit.prevent="apply">
                <UiMobileField
                    v-model="nik"
                    label="NIK"
                    name="nik"
                    placeholder="Masukkan NIK"
                    autocomplete="off"
                    :error="fieldError"
                    required
                    @input="fieldError = ''"
                />
                <UiMobilePicker v-model="passenger" label="User" :options="options" />
                <UiMobileField
                    v-model="note"
                    label="Catatan"
                    multiline
                    placeholder="Tambahkan catatan"
                    :maxlength="300"
                    hint="Opsional"
                />
                <UiMobileButton type="submit" variant="secondary"
                    ><Check :size="18" aria-hidden="true" />Terapkan pilihan</UiMobileButton
                >
            </form>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-status">
            <h2 id="components-status">Status</h2>
            <div class="ui-mobile-status-group">
                <UiMobileStatus>Belum mulai</UiMobileStatus
                ><UiMobileStatus tone="warning">Menunggu</UiMobileStatus
                ><UiMobileStatus tone="success">Selesai</UiMobileStatus
                ><UiMobileStatus tone="danger">Perlu diperiksa</UiMobileStatus>
            </div>
        </section>

        <section class="ui-mobile-component-section" aria-labelledby="components-data">
            <h2 id="components-data">Tampilan data</h2>
            <div class="ui-mobile-state-controls" role="group" aria-label="Kondisi data">
                <button
                    v-for="state in states"
                    :key="state.value"
                    type="button"
                    :aria-pressed="dataState === state.value"
                    @click="dataState = state.value"
                >
                    {{ state.label }}
                </button>
            </div>
            <div class="ui-mobile-data-preview">
                <div v-if="dataState === 'ready'" class="ui-mobile-panel ui-mobile-summary">
                    <span class="ui-mobile-summary-label"
                        >Berangkat<UiMobileStatus tone="success">Selesai</UiMobileStatus></span
                    >
                    <h3>{{ summary.label }}</h3>
                    <p>Jemput {{ summary.time }}</p>
                    <div class="ui-mobile-summary-foot">
                        <span><Car :size="19" :stroke-width="1.85" aria-hidden="true" />H 1699 PQ</span
                        ><strong>AST 1</strong>
                    </div>
                </div>
                <UiMobileState v-else :state="dataState" @retry="retry" />
            </div>
            <ul class="ui-mobile-driver-preview-list" aria-label="Kondisi di halaman Riwayat">
                <li v-for="example in uiMobileHistoryStateExamples" :key="example.key">
                    <UiMobileLink
                        :to="{ name: 'ui-mobile-driver-history', query: { kondisi: example.key } }"
                    >
                        {{ example.label }}<ChevronRight :size="18" aria-hidden="true" />
                    </UiMobileLink>
                </li>
            </ul>
        </section>
        <UiMobileLink :to="{ name: 'ui-mobile-driver' }" class="ui-mobile-action"
            >Buka portal Driver<ArrowRight :size="18" aria-hidden="true"
        /></UiMobileLink>
    </section>
    <UiMobileSheet
        v-model:open="sheet"
        title="Ringkasan jemputan"
        description="User dan kendaraan yang dipilih."
    >
        <dl class="ui-mobile-details">
            <div>
                <dt>User</dt>
                <dd>{{ summary.label }}</dd>
            </div>
            <div>
                <dt>Waktu jemput</dt>
                <dd>{{ summary.time }}</dd>
            </div>
            <div>
                <dt>Kendaraan</dt>
                <dd>Toyota Innova Reborn<small>H 1699 PQ</small></dd>
            </div>
            <div v-if="appliedNote">
                <dt>Catatan</dt>
                <dd>{{ appliedNote }}</dd>
            </div>
        </dl>
        <UiMobileButton class="ui-mobile-sheet-action" @click="sheet = false"
            >Tutup ringkasan</UiMobileButton
        >
    </UiMobileSheet>
</template>

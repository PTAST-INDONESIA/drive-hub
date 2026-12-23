<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import { ChevronRight } from '@lucide/vue';
import { motion, useReducedMotion } from 'motion-v';
import UiMobileButton from '@/components/app/UiMobileButton.vue';
import UiMobileHistoryFilter from '@/components/app/UiMobileHistoryFilter.vue';
import UiMobileHistoryPagination from '@/components/app/UiMobileHistoryPagination.vue';
import UiMobileSheet from '@/components/app/UiMobileSheet.vue';
import UiMobileState from '@/components/app/UiMobileState.vue';
import UiMobileStatus from '@/components/app/UiMobileStatus.vue';
import {
    historyDayDate,
    historyRanges,
    uiMobileBusinessDay,
} from '@/composables/useUiMobileHistory';
import { portalDuration, portalTime } from '@/lib/mobile-portal';
import { apiErrors, apiMessage, http } from '@/services/http';

interface HistoryEntry {
    id: string;
    day: string;
    clock_out_at: string | null;
    clock_out_location: string | null;
    vehicle: { model: string; plate_number: string } | null;
    clock_in_at?: string;
    clock_in_location?: string | null;
    duration_minutes?: number | null;
    corrected?: boolean;
    recipient_name?: string | null;
    driver_name?: string | null;
    assigned_at?: string | null;
    closed_by_admin?: boolean;
}

const props = defineProps<{ portal: 'driver' | 'user' }>();
const isDriver = computed(() => props.portal === 'driver');
const reduced = useReducedMotion();
const now = Date.now();
const range = ref(historyRanges(now).month);
const page = ref(1);
const pageCount = ref(1);
const entries = ref<HistoryEntry[]>([]);
const state = ref<'loading' | 'ready' | 'error'>('loading');
const error = ref('');
const detailsOpen = ref(false);
const selected = ref<HistoryEntry | null>(null);
const shortDate = new Intl.DateTimeFormat('id-ID', {
    timeZone: 'Asia/Jakarta',
    day: 'numeric',
    month: 'short',
});
const weekday = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', weekday: 'short' });
const fullDate = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'full' });
let request: AbortController | null = null;

async function load(): Promise<void> {
    request?.abort();
    const current = new AbortController();
    request = current;
    state.value = 'loading';
    error.value = '';
    try {
        const { data } = await http.get<{ data: HistoryEntry[]; meta: { last_page: number } }>(
            '/portal/history',
            {
                params: { ...range.value, page: page.value },
                signal: current.signal,
            },
        );
        if (current.signal.aborted) return;
        pageCount.value = data.meta.last_page;
        if (page.value > pageCount.value) {
            page.value = pageCount.value;
            return;
        }
        entries.value = data.data;
        state.value = 'ready';
    } catch (reason) {
        if (current.signal.aborted) return;
        error.value = Object.values(apiErrors(reason)).flat()[0] ?? apiMessage(reason);
        state.value = 'error';
    }
}

watch(range, () => {
    page.value = 1;
    pageCount.value = 1;
});
watch([range, page], () => void load(), { immediate: true });
onScopeDispose(() => request?.abort());

function showDetails(entry: HistoryEntry): void {
    selected.value = entry;
    detailsOpen.value = true;
}

function timeOnDay(value: string | null | undefined, day: string): string {
    if (!value) return '—';
    const timestamp = Date.parse(value);
    const time = portalTime(value);
    return uiMobileBusinessDay(timestamp) === day
        ? time
        : `${time} · ${shortDate.format(timestamp)}`;
}
</script>

<template>
    <section class="ui-mobile-standard ui-mobile-history-page" aria-labelledby="live-history-title">
        <h1 id="live-history-title" class="ui-mobile-sr-only">Riwayat</h1>
        <UiMobileHistoryFilter v-model="range" :now="now" />
        <UiMobileState
            v-if="state !== 'ready'"
            :state="state"
            :description="error"
            skeleton="history"
            @retry="load"
        />
        <UiMobileState
            v-else-if="!entries.length"
            state="empty"
            :title="
                isDriver
                    ? 'Tidak ada absensi pada rentang ini'
                    : 'Tidak ada layanan pada rentang ini'
            "
        />
        <motion.ul
            v-else
            :key="`${range.start}:${range.end}:${page}`"
            class="ui-mobile-history-list"
            :aria-label="isDriver ? 'Riwayat absensi' : 'Riwayat layanan'"
            :initial="reduced ? false : { opacity: 0.7, y: 5 }"
            :animate="{ opacity: 1, y: 0 }"
        >
            <li v-for="entry in entries" :key="entry.id">
                <UiMobileButton
                    variant="quiet"
                    class="ui-mobile-history-row"
                    aria-haspopup="dialog"
                    @click="showDetails(entry)"
                >
                    <time :datetime="entry.day" class="ui-mobile-history-day">
                        {{ shortDate.format(historyDayDate(entry.day)) }}
                        <small>{{ weekday.format(historyDayDate(entry.day)) }}</small>
                    </time>
                    <span class="ui-mobile-history-row-text">
                        <strong v-if="isDriver" :class="{ 'is-waiting': !entry.clock_out_at }">{{
                            entry.clock_out_at
                                ? portalDuration(entry.duration_minutes)
                                : 'Belum Clock Out'
                        }}</strong>
                        <strong v-else>{{ entry.driver_name ?? 'Layanan pulang' }}</strong>
                        <span v-if="isDriver">
                            {{ timeOnDay(entry.clock_in_at, entry.day) }} –
                            {{ timeOnDay(entry.clock_out_at, entry.day) }}
                        </span>
                        <span v-else>{{
                            entry.clock_out_at
                                ? [timeOnDay(entry.clock_out_at, entry.day), entry.clock_out_location]
                                      .filter(Boolean)
                                      .join(' · ')
                                : 'Menunggu Clock Out'
                        }}</span>
                    </span>
                    <ChevronRight :size="18" aria-hidden="true" />
                </UiMobileButton>
            </li>
        </motion.ul>
        <UiMobileHistoryPagination v-model="page" :page-count="pageCount" />
        <UiMobileSheet
            v-model:open="detailsOpen"
            :title="selected ? fullDate.format(historyDayDate(selected.day)) : 'Detail riwayat'"
            description="Waktu dalam WIB."
        >
            <div v-if="selected" class="ui-mobile-panel">
                <UiMobileStatus
                    v-if="selected.corrected || selected.closed_by_admin"
                    tone="neutral"
                >
                    {{ selected.closed_by_admin ? 'Ditutup admin' : 'Dikoreksi' }}
                </UiMobileStatus>
                <dl class="ui-mobile-user-pickup-details">
                    <div v-if="isDriver">
                        <dt>Clock In</dt>
                        <dd>
                            {{ timeOnDay(selected.clock_in_at, selected.day)
                            }}<small v-if="selected.clock_in_location">{{
                                selected.clock_in_location
                            }}</small>
                        </dd>
                    </div>
                    <div v-else>
                        <dt>Driver</dt>
                        <dd>{{ selected.driver_name }}</dd>
                    </div>
                    <div v-if="!isDriver">
                        <dt>Drive In</dt>
                        <dd>{{ timeOnDay(selected.assigned_at, selected.day) }}</dd>
                    </div>
                    <div>
                        <dt>Clock Out</dt>
                        <dd>
                            {{ timeOnDay(selected.clock_out_at, selected.day)
                            }}<small v-if="selected.clock_out_location">{{
                                selected.clock_out_location
                            }}</small>
                        </dd>
                    </div>
                    <div v-if="isDriver && selected.recipient_name">
                        <dt>Penerima layanan</dt>
                        <dd>{{ selected.recipient_name }}</dd>
                    </div>
                    <div v-if="selected.vehicle">
                        <dt>Kendaraan</dt>
                        <dd>
                            {{ selected.vehicle.model
                            }}<small>{{ selected.vehicle.plate_number }}</small>
                        </dd>
                    </div>
                    <div v-if="isDriver && selected.duration_minutes != null">
                        <dt>Waktu kerja</dt>
                        <dd>{{ portalDuration(selected.duration_minutes) }}</dd>
                    </div>
                </dl>
            </div>
        </UiMobileSheet>
    </section>
</template>

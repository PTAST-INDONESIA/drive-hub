<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowRight, Clock3, LogIn, MapPin } from '@lucide/vue';
import UiMobileButton from './UiMobileButton.vue';
import UiMobileAttendanceSync from './UiMobileAttendanceSync.vue';
import UiMobileLink from './UiMobileLink.vue';
import UiMobileAttendanceLocationSheet from './UiMobileAttendanceLocationSheet.vue';
import UiMobileState from './UiMobileState.vue';
import UiMobileStatus from './UiMobileStatus.vue';
import { useDriverClockIn } from '@/composables/useDriverClockIn';
import { portalTime } from '@/lib/mobile-portal';

const {
    attendance,
    loading,
    saving,
    loadError,
    pending,
    saveError,
    location,
    canConfirm,
    checkLocation,
    resetLocation,
    load,
    clockIn,
} = useDriverClockIn();
const session = computed(() => attendance.value?.session);
const clockInOpen = ref(false);
const workMinutes = ref(0);

watch(clockInOpen, (open) => {
    if (open) void checkLocation();
    else resetLocation();
});
watch([session, pending], ([active, queued]) => {
    if (active || queued) clockInOpen.value = false;
});

async function confirmClockIn(): Promise<void> {
    if (await clockIn()) clockInOpen.value = false;
}

watch(session, (activeSession, _, onCleanup) => {
    if (!activeSession) return;
    const startedAt = performance.now();
    const updateMinutes = () => {
        const seconds = activeSession.elapsed_seconds + (performance.now() - startedAt) / 1000;
        workMinutes.value = Math.floor(seconds / 60);
    };
    updateMinutes();
    const clock = setInterval(updateMinutes, 1000);
    onCleanup(() => clearInterval(clock));
});
</script>

<template>
    <UiMobileAttendanceSync
        v-if="pending"
        action="Clock In"
        :sending="saving"
        :message="saveError"
        @retry="clockIn"
    />
    <UiMobileState v-else-if="loading" state="loading" />
    <UiMobileState
        v-else-if="loadError"
        state="error"
        title="Status kerja belum dapat dimuat"
        :description="loadError"
        @retry="load"
    />
    <UiMobileState
        v-else-if="!attendance?.profile_configured"
        state="empty"
        title="Profil Driver belum diatur"
        description="Hubungi admin."
    />
    <div v-else class="ui-mobile-driver-day">
        <section
            v-if="!session"
            class="ui-mobile-panel ui-mobile-driver-cta"
            aria-labelledby="driver-clockin-title"
            :aria-busy="saving"
        >
            <div class="ui-mobile-driver-cta-head">
                <span class="ui-mobile-phase-icon" aria-hidden="true">
                    <Clock3 :size="20" />
                </span>
                <h2 id="driver-clockin-title">Absensi</h2>
            </div>
            <UiMobileButton :loading="saving" aria-haspopup="dialog" @click="clockInOpen = true">
                <LogIn v-if="!saving" :size="18" aria-hidden="true" />
                {{ saving ? 'Memproses Clock In…' : 'Clock In' }}
            </UiMobileButton>
            <p
                v-if="saveError && !clockInOpen"
                class="ui-mobile-field-message ui-mobile-field-message--danger"
                role="alert"
            >
                {{ saveError }}
            </p>
        </section>
        <section v-else class="ui-mobile-panel" aria-labelledby="driver-work-title">
            <div class="ui-mobile-work-heading">
                <div>
                    <h2 id="driver-work-title">Waktu kerja</h2>
                    <p class="ui-mobile-work-duration">
                        <span>{{ Math.floor(workMinutes / 60) }}<small> jam</small></span>
                        <span>{{ workMinutes % 60 }}<small> menit</small></span>
                    </p>
                </div>
                <UiMobileStatus :tone="session.return_started ? 'warning' : 'success'">
                    {{ session.return_started ? 'Menunggu Clock Out' : 'Sedang bekerja' }}
                </UiMobileStatus>
            </div>
            <dl class="ui-mobile-work-times">
                <div>
                    <dt>Clock In</dt>
                    <dd>
                        <strong
                            ><time :datetime="session.clock_in_at">{{
                                portalTime(session.clock_in_at)
                            }}</time></strong
                        >
                    </dd>
                </div>
                <div v-if="session.location_name">
                    <dt>Lokasi Clock In</dt>
                    <dd>
                        <span
                            ><MapPin :size="15" aria-hidden="true" />{{
                                session.location_name
                            }}</span
                        >
                    </dd>
                </div>
            </dl>
            <UiMobileLink
                :to="{ name: 'driver-live-service' }"
                class="ui-mobile-action ui-mobile-work-action"
            >
                {{ session.return_started ? 'Lihat layanan' : 'Drive In Pulang'
                }}<ArrowRight :size="18" aria-hidden="true" />
            </UiMobileLink>
        </section>
    </div>
    <UiMobileAttendanceLocationSheet
        v-model:open="clockInOpen"
        action="Clock In"
        :location="location"
        :saving="saving"
        :can-confirm="canConfirm"
        @confirm="confirmClockIn"
        @refresh="checkLocation"
    />
</template>

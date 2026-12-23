<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Car,
    Check,
    Clock3,
    MapPin,
    UserRound,
} from '@lucide/vue';
import { toast } from 'vue-sonner';
import UiMobileButton from '@/components/app/UiMobileButton.vue';
import UiMobileGreeting from '@/components/app/UiMobileGreeting.vue';
import UiMobileHomeMotion from '@/components/app/UiMobileHomeMotion.vue';
import UiMobileStatus from '@/components/app/UiMobileStatus.vue';
import { uiMobileSchedule as schedule } from '@/mocks/ui-mobile';
import { formatUiMobileAttendanceTime } from '@/mocks/ui-mobile-attendance';
import {
    uiMobileDepartureUsers as users,
    uiMobileDepartureVehicles as vehicles,
} from '@/mocks/ui-mobile-departure';
import { useUiMobileStore } from '@/stores/ui-mobile';

const preview = useUiMobileStore();
const profile = preview.profiles.user;
const now = ref(Date.now());
const confirmation = ref<HTMLParagraphElement | null>(null);
let clockTimer: ReturnType<typeof setInterval>;
onMounted(() => {
    clockTimer = setInterval(() => {
        now.value = Date.now();
    }, 1000);
});
onUnmounted(() => clearInterval(clockTimer));

const departure = computed(() => {
    const record = preview.departureToday(undefined, now.value);
    return record?.userId === profile.id ? record : null;
});
const returning = computed(() => {
    const record = preview.returnToday(undefined, now.value);
    return record?.userId === profile.id ? record : null;
});
const trip = computed(() => returning.value ?? departure.value);
const clockTime = computed(() => new Date(now.value + (trip.value?.timeOffset ?? 0)));
const assignedVehicle = computed(() =>
    vehicles.find((vehicle) => vehicle.id === trip.value?.vehicleId),
);
const pickupTime = users.find((user) => user.id === profile.id)?.pickup ?? schedule.departureTime;
const tripTime = computed(() =>
    returning.value ? formatUiMobileAttendanceTime(returning.value.startedAt) : pickupTime,
);
const completion = computed(() => departure.value?.completion);
const droppedAt = computed(() => returning.value?.droppedAt ?? null);
const closed = computed(() => !!preview.clockOutToday(undefined, now.value));
const canBoard = computed(
    () => !returning.value && departure.value !== null && !completion.value && !closed.value,
);
const canDrop = computed(
    () => returning.value !== null && droppedAt.value === null && !closed.value,
);
const status = computed(() => {
    if (returning.value)
        return droppedAt.value === null
            ? ({ label: 'Dalam perjalanan', tone: 'success' } as const)
            : ({ label: 'Sudah turun', tone: 'success' } as const);
    if (completion.value?.kind === 'boarding')
        return { label: 'Sudah naik', tone: 'success' } as const;
    if (completion.value?.kind === 'exception')
        return { label: 'Disahkan GA/IT', tone: 'neutral' } as const;
    if (departure.value) return { label: 'Driver berangkat', tone: 'success' } as const;
    return { label: 'Terjadwal', tone: 'neutral' } as const;
});

async function confirmBoarding(): Promise<void> {
    if (!canBoard.value) return;
    if (!preview.confirmBoarding(profile.id)) {
        toast.error('Konfirmasi belum tercatat. Coba lagi.');
        return;
    }
    toast.success('Konfirmasi naik tercatat.', { id: 'ui-mobile-user-boarded' });
    await nextTick();
    confirmation.value?.focus();
}

async function confirmDropoff(): Promise<void> {
    if (!canDrop.value) return;
    if (!preview.confirmDropoff(profile.id)) {
        toast.error('Konfirmasi belum tercatat. Coba lagi.');
        return;
    }
    toast.success('Konfirmasi turun tercatat.', { id: 'ui-mobile-user-dropped-off' });
    await nextTick();
    confirmation.value?.focus();
}
</script>

<template>
    <section class="ui-mobile-dashboard">
        <UiMobileGreeting :name="profile.name" :now="clockTime" />

        <UiMobileHomeMotion
            :key="returning ? 'return' : 'departure'"
            area="content"
            class="ui-mobile-dashboard-content ui-mobile-user-day"
        >
            <section
                class="ui-mobile-panel ui-mobile-user-pickup"
                aria-labelledby="ui-mobile-user-pickup-title"
            >
                <div class="ui-mobile-user-pickup-top">
                    <h2 id="ui-mobile-user-pickup-title">
                        <ArrowDownLeft v-if="returning" :size="17" aria-hidden="true" />
                        <ArrowUpRight v-else :size="17" aria-hidden="true" />
                        {{ returning ? 'Pengantaran pulang' : 'Penjemputan' }}
                    </h2>
                    <UiMobileStatus :tone="status.tone">{{ status.label }}</UiMobileStatus>
                </div>
                <time class="ui-mobile-user-pickup-time" :datetime="tripTime.replace('.', ':')">{{
                    tripTime
                }}</time>
                <p class="ui-mobile-user-pickup-place">
                    <Clock3 v-if="returning" :size="16" aria-hidden="true" />
                    <MapPin v-else :size="16" aria-hidden="true" />
                    {{ returning ? 'Pulang dimulai' : schedule.pickup }}
                </p>

                <dl v-if="trip" class="ui-mobile-user-pickup-details">
                    <div>
                        <dt><UserRound :size="17" aria-hidden="true" />Driver</dt>
                        <dd>{{ preview.profiles.driver.name }}</dd>
                    </div>
                    <div v-if="assignedVehicle">
                        <dt><Car :size="18" :stroke-width="1.85" aria-hidden="true" />Kendaraan</dt>
                        <dd>
                            {{ assignedVehicle.model
                            }}<small>{{ assignedVehicle.plateNumber }}</small>
                        </dd>
                    </div>
                </dl>
            </section>

            <UiMobileButton v-if="canDrop" @click="confirmDropoff">
                <Check :size="19" aria-hidden="true" />Konfirmasi turun
            </UiMobileButton>
            <p
                v-else-if="droppedAt !== null"
                ref="confirmation"
                class="ui-mobile-user-confirmation"
                tabindex="-1"
            >
                <Check :size="18" aria-hidden="true" />Turun pukul
                {{ formatUiMobileAttendanceTime(droppedAt) }}
            </p>
            <UiMobileButton v-else-if="canBoard" @click="confirmBoarding">
                <Check :size="19" aria-hidden="true" />Konfirmasi naik
            </UiMobileButton>
            <p
                v-else-if="!returning && completion?.kind === 'boarding'"
                ref="confirmation"
                class="ui-mobile-user-confirmation"
                tabindex="-1"
            >
                <Check :size="18" aria-hidden="true" />Naik pukul
                {{ formatUiMobileAttendanceTime(completion.at) }}
            </p>
            <p
                v-else-if="!returning && completion?.kind === 'exception'"
                class="ui-mobile-user-confirmation"
                role="status"
            >
                Konfirmasi User belum ada.
            </p>
            <section
                v-if="!returning && completion"
                class="ui-mobile-user-next"
                aria-label="Layanan Pulang"
            >
                <span class="ui-mobile-phase-icon ui-mobile-phase-icon--return"
                    ><ArrowDownLeft :size="18" aria-hidden="true"
                /></span>
                <h2>Pulang</h2>
                <span>Belum dimulai</span>
            </section>
        </UiMobileHomeMotion>
    </section>
</template>

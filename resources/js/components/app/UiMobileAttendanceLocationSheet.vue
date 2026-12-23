<script setup lang="ts">
import { computed } from 'vue';
import { LocateFixed, MapPin, RotateCw } from '@lucide/vue';
import UiMobileButton from './UiMobileButton.vue';
import UiMobileSheet from './UiMobileSheet.vue';
import UiMobileStatus from './UiMobileStatus.vue';
import type { AttendanceLocationPreview } from '@/composables/useAttendanceLocation';

const props = defineProps<{
    action: 'Clock In' | 'Clock Out';
    location: AttendanceLocationPreview | null;
    canConfirm: boolean;
    saving: boolean;
}>();
defineEmits<{ confirm: []; refresh: [] }>();
const open = defineModel<boolean>('open', { default: false });

const checkingLocation = computed(() => props.location?.state === 'checking');
const validLocation = computed(
    () => props.location?.state === 'checked' && props.location.result.status === 'inside',
);
const locationDisplay = computed(() => {
    const preview = props.location;
    if (preview?.state === 'error') return { ...preview, tone: 'warning' };
    if (preview?.state !== 'checked') return { title: 'Memeriksa lokasi…', tone: 'neutral' };

    const result = preview.result;
    switch (result.status) {
        case 'inside':
            return { title: result.location_name, tone: 'success' };
        case 'outside':
            return {
                title: 'Di luar radius',
                tone: 'danger',
                nearest: result.nearest_location_name,
            };
        case 'uncertain':
            return {
                title: 'Lokasi belum akurat',
                tone: 'warning',
                message: 'Pindah ke area terbuka, lalu perbarui lokasi.',
            };
        case 'ambiguous':
            return {
                title: 'Titik absensi tumpang tindih',
                tone: 'warning',
                message: 'Hubungi admin.',
            };
        case 'unconfigured':
            return {
                title: 'Lokasi absensi belum diatur',
                tone: 'warning',
                message: 'Hubungi admin.',
            };
    }
});
</script>

<template>
    <UiMobileSheet
        v-model:open="open"
        :title="action"
        :description="`Periksa lokasi sebelum mengonfirmasi ${action}.`"
    >
        <div
            class="ui-mobile-location-result"
            :class="{ 'is-checking': checkingLocation }"
            role="status"
            :aria-busy="checkingLocation"
        >
            <span
                class="ui-mobile-location-icon"
                :class="`ui-mobile-location-icon--${locationDisplay.tone}`"
                aria-hidden="true"
            >
                <LocateFixed v-if="checkingLocation" :size="22" />
                <MapPin v-else :size="22" />
            </span>
            <div>
                <h3>{{ locationDisplay.title }}</h3>
                <span
                    v-if="checkingLocation"
                    class="ui-mobile-skeleton ui-mobile-skeleton--short"
                    aria-hidden="true"
                />
                <p v-else-if="locationDisplay.nearest">
                    Lokasi terdekat · {{ locationDisplay.nearest }}
                </p>
                <p v-else-if="locationDisplay.message">{{ locationDisplay.message }}</p>
            </div>
            <UiMobileStatus v-if="validLocation" tone="success">Dalam radius</UiMobileStatus>
        </div>
        <div class="ui-mobile-location-actions ui-mobile-form">
            <UiMobileButton :loading="saving" :disabled="!canConfirm" @click="$emit('confirm')">
                {{ saving ? `Mencatat ${action}…` : `Konfirmasi ${action}` }}
            </UiMobileButton>
            <UiMobileButton
                variant="secondary"
                :disabled="checkingLocation || saving"
                @click="$emit('refresh')"
            >
                <RotateCw :size="17" aria-hidden="true" />Perbarui lokasi
            </UiMobileButton>
        </div>
    </UiMobileSheet>
</template>

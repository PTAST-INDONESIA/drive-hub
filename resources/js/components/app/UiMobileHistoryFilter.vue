<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { CalendarDays, ChevronDown } from '@lucide/vue';
import UiMobileButton from './UiMobileButton.vue';
import UiMobileField from './UiMobileField.vue';
import UiMobileSheet from './UiMobileSheet.vue';
import {
    historyDayDate,
    historyRanges,
    type UiMobileDateRange,
} from '@/composables/useUiMobileHistory';

const props = defineProps<{ now: number }>();
const range = defineModel<UiMobileDateRange>({ required: true });
const ranges = historyRanges(props.now);
const presets = [
    { label: 'Bulan ini', range: ranges.month },
    { label: 'Bulan lalu', range: ranges.lastMonth },
    { label: '7 hari terakhir', range: ranges.lastWeek },
];
const filterOpen = ref(false);
const draftStart = ref('');
const draftEnd = ref('');
const startError = ref('');
const endError = ref('');
const shortDateFormat = new Intl.DateTimeFormat('id-ID', {
    timeZone: 'Asia/Jakarta',
    day: 'numeric',
    month: 'short',
});
const rangeDateFormat = new Intl.DateTimeFormat('id-ID', {
    timeZone: 'Asia/Jakarta',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
});
const rangeLabel = computed(() => {
    const { start, end } = range.value;
    const endText = rangeDateFormat.format(historyDayDate(end));
    if (start === end) return endText;
    if (start.slice(0, 7) === end.slice(0, 7)) return `${Number(start.slice(-2))}–${endText}`;
    const startText = (
        start.slice(0, 4) === end.slice(0, 4) ? shortDateFormat : rangeDateFormat
    ).format(historyDayDate(start));
    return `${startText} – ${endText}`;
});

function openFilter(): void {
    draftStart.value = range.value.start;
    draftEnd.value = range.value.end;
    startError.value = '';
    endError.value = '';
    filterOpen.value = true;
}

function applyRange(next: UiMobileDateRange): void {
    range.value = { ...next };
    filterOpen.value = false;
}

async function applyCustomRange(event: SubmitEvent): Promise<void> {
    const dateFormat = /^\d{4}-\d{2}-\d{2}$/;
    const form = event.currentTarget as HTMLFormElement;
    startError.value = dateFormat.test(draftStart.value) ? '' : 'Isi tanggal mulai.';
    endError.value = dateFormat.test(draftEnd.value) ? '' : 'Isi tanggal akhir.';
    if (!startError.value && !endError.value && draftEnd.value < draftStart.value) {
        endError.value = 'Tanggal akhir mendahului tanggal mulai.';
    }
    if (startError.value || endError.value) {
        await nextTick();
        (form.elements.namedItem(startError.value ? 'start' : 'end') as HTMLInputElement).focus();
        return;
    }
    applyRange({ start: draftStart.value, end: draftEnd.value });
}
</script>

<template>
    <UiMobileButton
        variant="secondary"
        class="ui-mobile-history-filter"
        aria-haspopup="dialog"
        :aria-expanded="filterOpen"
        @click="openFilter"
    >
        <span class="ui-mobile-history-filter-icon" aria-hidden="true">
            <CalendarDays :size="19" />
        </span>
        <span class="ui-mobile-history-filter-copy"
            ><small>Rentang tanggal</small><strong>{{ rangeLabel }}</strong></span
        >
        <ChevronDown :size="18" aria-hidden="true" />
    </UiMobileButton>

    <UiMobileSheet
        v-model:open="filterOpen"
        title="Rentang tanggal"
        description="Pilih tanggal mulai dan akhir untuk menyaring riwayat."
    >
        <div class="ui-mobile-history-presets" role="group" aria-label="Rentang cepat">
            <UiMobileButton
                v-for="preset in presets"
                :key="preset.label"
                :aria-pressed="range.start === preset.range.start && range.end === preset.range.end"
                :variant="
                    range.start === preset.range.start && range.end === preset.range.end
                        ? 'secondary'
                        : 'quiet'
                "
                @click="applyRange(preset.range)"
            >
                {{ preset.label }}
            </UiMobileButton>
        </div>
        <form class="ui-mobile-form" novalidate @submit.prevent="applyCustomRange">
            <div class="ui-mobile-history-date-fields">
                <UiMobileField
                    v-model="draftStart"
                    name="start"
                    type="date"
                    label="Tanggal mulai"
                    :error="startError"
                    required
                    @input="
                        startError = '';
                        endError = '';
                    "
                />
                <UiMobileField
                    v-model="draftEnd"
                    name="end"
                    type="date"
                    label="Tanggal akhir"
                    :error="endError"
                    required
                    @input="endError = ''"
                />
            </div>
            <UiMobileButton type="submit">Tampilkan</UiMobileButton>
        </form>
    </UiMobileSheet>
</template>

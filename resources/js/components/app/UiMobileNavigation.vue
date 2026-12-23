<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { House, History, UserRound, Route } from '@lucide/vue';
import UiMobileLink from './UiMobileLink.vue';
import type { UiMobileRole } from '@/lib/ui-mobile-storage';

const props = defineProps<{ portal: UiMobileRole }>();
const route = useRoute();
const destinations = computed(() => [
    { section: 'home', suffix: '', label: 'Beranda', icon: House },
    ...(props.portal === 'driver'
        ? [{ section: 'service', suffix: '-service', label: 'Layanan', icon: Route }]
        : []),
    { section: 'history', suffix: '-history', label: 'Riwayat', icon: History },
    { section: 'account', suffix: '-account', label: 'Akun', icon: UserRound },
]);
</script>

<template>
    <nav
        class="ui-mobile-nav"
        :class="{ 'ui-mobile-nav--four': portal === 'driver' }"
        aria-label="Menu portal"
    >
        <UiMobileLink
            v-for="item in destinations"
            :key="item.section"
            :to="
                route.meta.livePortal
                    ? { name: `${portal}-live-${item.section}` }
                    : {
                          name: `ui-mobile-${portal}${item.suffix}`,
                          query: portal === 'driver' ? { hari: route.query.hari } : undefined,
                      }
            "
            class="ui-mobile-nav-link"
            :class="{ 'is-current': route.meta.section === item.section }"
            :aria-current="route.meta.section === item.section ? 'page' : undefined"
        >
            <span
                v-if="route.meta.section === item.section"
                class="ui-mobile-nav-bar"
                aria-hidden="true"
            />
            <component
                :is="item.icon"
                :size="21"
                :stroke-width="route.meta.section === item.section ? 2.25 : 1.75"
                aria-hidden="true"
            />
            <span>{{ item.label }}</span>
        </UiMobileLink>
    </nav>
</template>

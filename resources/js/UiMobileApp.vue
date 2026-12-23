<script setup lang="ts">
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { RouterView, useRoute } from 'vue-router';
import { MotionConfig, motion, useReducedMotion } from 'motion-v';
import { Toaster } from 'vue-sonner';
import { WifiOff } from '@lucide/vue';
import AppBrand from '@/components/app/AppBrand.vue';
import UiMobileNavigation from '@/components/app/UiMobileNavigation.vue';
import { useUiMobileEnvironment } from '@/composables/useUiMobileEnvironment';
import 'vue-sonner/style.css';

const UiMobilePortalPicker = defineAsyncComponent(
    () => import('@/components/app/UiMobilePortalPicker.vue'),
);

const route = useRoute();
const reduced = useReducedMotion();
const { offline, keyboardInset, viewportStyle } = useUiMobileEnvironment();
const content = ref<HTMLElement | null>(null);
const isHome = computed(() => route.meta.section === 'home');
const livePortal = computed(() => route.meta.livePortal === true);
const portal = computed(() =>
    route.meta.portal === 'driver' || route.meta.portal === 'user' ? route.meta.portal : null,
);
watch(
    () => route.path,
    () => content.value?.focus({ preventScroll: true }),
    { flush: 'post' },
);

function skipToContent(): void {
    content.value?.focus({ preventScroll: true });
    content.value?.scrollIntoView({ block: 'start' });
}
</script>

<template>
    <MotionConfig :transition="{ type: 'spring', bounce: 0, duration: 0.3 }" reduced-motion="user">
        <div
            class="ui-mobile"
            :style="viewportStyle"
            :class="{
                'ui-mobile--with-nav': portal,
                'ui-mobile--offline': offline,
                'ui-mobile--keyboard': keyboardInset > 0,
            }"
        >
            <div id="ui-mobile-layer-root" />
            <a class="ui-mobile-skip" href="#ui-mobile-content" @click.prevent="skipToContent"
                >Lewati ke konten</a
            >
            <div v-if="offline" class="ui-mobile-connection-notice" role="status">
                <WifiOff :size="16" aria-hidden="true" />Tidak ada koneksi
            </div>
            <header v-if="route.meta.section !== 'login'" class="ui-mobile-header">
                <AppBrand compact company-name="PT AST INDONESIA" class="ui-mobile-brand" />
                <UiMobilePortalPicker v-if="!livePortal && portal" :portal="portal" />
            </header>
            <main id="ui-mobile-content" ref="content" tabindex="-1" class="ui-mobile-content">
                <RouterView v-slot="{ Component }">
                    <motion.div
                        :key="route.path"
                        :initial="isHome ? false : { opacity: 0, y: reduced ? 0 : 8 }"
                        :animate="{ opacity: 1, y: 0 }"
                        :transition="
                            reduced
                                ? { type: 'tween', duration: 0.12, ease: 'easeOut' }
                                : { type: 'spring', bounce: 0, duration: 0.25 }
                        "
                        class="ui-mobile-route"
                    >
                        <component :is="Component" />
                    </motion.div>
                </RouterView>
            </main>
            <UiMobileNavigation v-if="portal" :key="portal" :portal="portal" />

            <Toaster
                position="top-center"
                :duration="2400"
                :visible-toasts="1"
                :toast-options="{ classes: { toast: 'ui-mobile-toast' } }"
            />
        </div>
    </MotionConfig>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Car, ChevronRight, Eye, EyeOff, UserRound } from '@lucide/vue';
import { toast } from 'vue-sonner';
import UiMobileLoginSurface from '@/components/app/UiMobileLoginSurface.vue';
import UiMobileButton from '@/components/app/UiMobileButton.vue';
import UiMobileField from '@/components/app/UiMobileField.vue';
import UiMobileSheet from '@/components/app/UiMobileSheet.vue';
import { uiMobileProfiles, uiMobileSamplePassword } from '@/mocks/ui-mobile';
import type { UiMobileRole } from '@/lib/ui-mobile-storage';
import { useUiMobileStore } from '@/stores/ui-mobile';

const router = useRouter();
const preview = useUiMobileStore();
const form = ref<HTMLFormElement | null>(null);
const nik = ref('');
const password = ref('');
const revealPassword = ref(false);
const accountSheet = ref(false);
const submitting = ref(false);
const nikError = ref('');
const passwordError = ref('');
const navigationError = ref('');
const roles = ['driver', 'user'] as const;
const selectedRole = computed(() =>
    roles.find((role) => uiMobileProfiles[role].nik === nik.value.trim().toUpperCase()),
);

function clearErrors(): void {
    nikError.value = '';
    passwordError.value = '';
    navigationError.value = '';
}

function fillAccount(role: UiMobileRole): void {
    nik.value = uiMobileProfiles[role].nik;
    password.value = preview.acceptsPassword(role, uiMobileSamplePassword)
        ? uiMobileSamplePassword
        : '';
    revealPassword.value = false;
    clearErrors();
    accountSheet.value = false;
}

async function focusField(name: 'nik' | 'password'): Promise<void> {
    await nextTick();
    (form.value?.elements.namedItem(name) as HTMLInputElement | null)?.focus();
}

async function signIn(): Promise<void> {
    if (submitting.value) return;
    clearErrors();
    if (!nik.value.trim() || !password.value) {
        nikError.value = nik.value.trim() ? '' : 'Isi NIK.';
        passwordError.value = password.value ? '' : 'Isi kata sandi.';
        await focusField(nikError.value ? 'nik' : 'password');
        return;
    }

    const role = selectedRole.value;
    if (!role || !preview.acceptsPassword(role, password.value)) {
        passwordError.value = 'NIK atau kata sandi salah.';
        await focusField('password');
        return;
    }

    submitting.value = true;
    try {
        const failure = await router.replace({ name: `ui-mobile-${role}` });
        if (failure) {
            navigationError.value = 'Portal belum dapat dibuka. Coba lagi.';
            return;
        }
        toast.success('Berhasil masuk.', { id: 'ui-mobile-login' });
    } catch {
        navigationError.value = 'Portal belum dapat dibuka. Coba lagi.';
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <UiMobileLoginSurface>
        <form
            ref="form"
            class="ui-mobile-form"
            autocomplete="off"
            novalidate
            @submit.prevent="signIn"
        >
            <UiMobileField
                v-model="nik"
                label="NIK"
                name="nik"
                autocapitalize="characters"
                :spellcheck="false"
                :error="nikError"
                :disabled="submitting"
                required
                @input="clearErrors"
            />
            <UiMobileField
                v-model="password"
                label="Kata sandi"
                name="password"
                :type="revealPassword ? 'text' : 'password'"
                :spellcheck="false"
                autocapitalize="none"
                :error="passwordError"
                :disabled="submitting"
                required
                @input="clearErrors"
            >
                <template #trailing>
                    <UiMobileButton
                        class="ui-mobile-password-toggle"
                        variant="quiet"
                        icon
                        aria-label="Tampilkan kata sandi"
                        :aria-pressed="revealPassword"
                        :disabled="submitting"
                        @click="revealPassword = !revealPassword"
                    >
                        <EyeOff v-if="revealPassword" :size="20" aria-hidden="true" />
                        <Eye v-else :size="20" aria-hidden="true" />
                    </UiMobileButton>
                </template>
            </UiMobileField>
            <p v-if="navigationError" class="ui-mobile-login-error" role="alert">
                {{ navigationError }}
            </p>
            <UiMobileButton
                type="submit"
                variant="secondary"
                class="ui-mobile-login-submit"
                :loading="submitting"
            >
                {{ submitting ? 'Membuka portal…' : 'Masuk' }}
            </UiMobileButton>
        </form>

        <UiMobileButton
            variant="quiet"
            class="ui-mobile-sample-button"
            aria-haspopup="dialog"
            :aria-expanded="accountSheet"
            @click="accountSheet = true"
        >
            Akun contoh
        </UiMobileButton>
    </UiMobileLoginSurface>
    <UiMobileSheet
        v-model:open="accountSheet"
        title="Akun contoh"
        description="Pilih akun untuk mengisi form masuk."
    >
        <button
            v-for="role in roles"
            :key="role"
            type="button"
            class="ui-mobile-choice ui-mobile-sample-choice"
            @click="fillAccount(role)"
        >
            <span class="ui-mobile-choice-avatar" aria-hidden="true">
                <Car v-if="role === 'driver'" :size="22" :stroke-width="1.85" />
                <UserRound v-else :size="21" />
            </span>
            <span>
                <strong>{{ role === 'driver' ? 'Driver' : 'User' }}</strong>
                <small>{{ uiMobileProfiles[role].nik }}</small>
            </span>
            <ChevronRight :size="18" aria-hidden="true" />
        </button>
    </UiMobileSheet>
</template>

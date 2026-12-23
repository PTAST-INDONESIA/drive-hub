<script setup lang="ts">
import { nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import UiMobileButton from '@/components/app/UiMobileButton.vue';
import UiMobileField from '@/components/app/UiMobileField.vue';
import UiMobilePasswordField from '@/components/app/UiMobilePasswordField.vue';
import { isAdminDestination, signInDestination } from '@/lib/auth-navigation';
import { apiErrors, apiMessage } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const form = ref<HTMLFormElement | null>(null);
const nik = ref('');
const password = ref('');
const busy = ref(false);
const nikError = ref('');
const passwordError = ref('');
const error = ref('');

async function focusInvalidField(): Promise<void> {
    const name = nikError.value ? 'nik' : passwordError.value ? 'password' : null;
    if (!name) return;
    await nextTick();
    (form.value?.elements.namedItem(name) as HTMLInputElement | null)?.focus();
}

async function signIn(): Promise<void> {
    if (busy.value) return;
    error.value = '';
    nikError.value = nik.value.trim() ? '' : 'Isi NIK.';
    passwordError.value = password.value ? '' : 'Isi kata sandi.';
    if (nikError.value || passwordError.value) {
        await focusInvalidField();
        return;
    }

    busy.value = true;
    try {
        await auth.signIn(nik.value, password.value);
        password.value = '';
        if (!auth.account) {
            error.value = 'Sesi belum dapat dimuat. Coba lagi.';
            return;
        }
        const destination = signInDestination(route.query.next, auth.account.role);
        if (isAdminDestination(destination)) {
            window.location.replace(destination);
            return;
        }
        if (await router.replace(destination)) {
            error.value = 'Portal belum dapat dibuka. Coba lagi.';
        }
    } catch (failure) {
        const fields = apiErrors(failure);
        nikError.value = fields.nik?.[0] ?? '';
        passwordError.value = fields.password?.[0] ?? '';
        if (!nikError.value && !passwordError.value) error.value = apiMessage(failure);
    } finally {
        busy.value = false;
    }
    await focusInvalidField();
}
</script>

<template>
    <form ref="form" class="ui-mobile-form" novalidate :aria-busy="busy" @submit.prevent="signIn">
        <p
            v-if="route.query.expired && !error && !nikError && !passwordError"
            class="ui-mobile-login-notice"
            role="status"
        >
            Sesi berakhir. Silakan masuk kembali.
        </p>
        <UiMobileField
            v-model="nik"
            name="nik"
            label="NIK"
            placeholder="Masukkan NIK"
            autocomplete="username"
            autocapitalize="none"
            :spellcheck="false"
            maxlength="50"
            :disabled="busy"
            :error="nikError"
            required
            @input="
                nikError = '';
                error = '';
            "
        />
        <UiMobilePasswordField
            v-model="password"
            name="password"
            label="Kata sandi"
            placeholder="Masukkan kata sandi"
            autocomplete="current-password"
            :disabled="busy"
            :error="passwordError"
            required
            @input="
                passwordError = '';
                error = '';
            "
        />
        <p v-if="error" class="ui-mobile-login-error" role="alert">{{ error }}</p>
        <UiMobileButton
            type="submit"
            variant="secondary"
            class="ui-mobile-login-submit"
            :loading="busy"
        >
            {{ busy ? 'Memproses…' : 'Masuk' }}
        </UiMobileButton>
    </form>
</template>

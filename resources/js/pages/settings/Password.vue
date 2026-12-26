<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps<{ hasPassword: boolean }>();

const current = ref<InstanceType<typeof Field> | null>(null);
const next = ref<InstanceType<typeof Field> | null>(null);

const form = useForm({ current_password: '', password: '', password_confirmation: '' });
const save = () =>
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: (errors) => {
            if (errors.password) {
                form.reset('password', 'password_confirmation');
                next.value?.focus();
            }
            if (errors.current_password) {
                form.reset('current_password');
                current.value?.focus();
            }
        },
    });
</script>

<template>
    <Head title="Heslo" />
    <GrosLayout title="Heslo" subtitle="Zmena hesla odhlási všetky ostatné zariadenia">
        <div class="g-page gros-rise">
            <form class="g-card" @submit.prevent="save">
                <p v-if="!hasPassword" class="g-note">Účet zatiaľ heslo nemá, prihlasuješ sa cez Apple. Tu si ho môžeš pridať.</p>
                <Field
                    v-else
                    ref="current"
                    v-model="form.current_password"
                    label="Terajšie heslo"
                    type="password"
                    required
                    autocomplete="current-password"
                    :error="form.errors.current_password"
                />
                <Field
                    ref="next"
                    v-model="form.password"
                    label="Nové heslo"
                    type="password"
                    required
                    autocomplete="new-password"
                    :error="form.errors.password"
                />
                <Field
                    v-model="form.password_confirmation"
                    label="Nové heslo ešte raz"
                    type="password"
                    required
                    autocomplete="new-password"
                    :error="form.errors.password_confirmation"
                />
                <div class="row">
                    <button type="submit" class="g-btn primary" :disabled="form.processing">
                        {{ hasPassword ? 'Zmeniť heslo' : 'Nastaviť heslo' }}
                    </button>
                    <span v-if="form.recentlySuccessful" class="g-note g-good" role="status">Heslo je zmenené</span>
                </div>
            </form>
        </div>
    </GrosLayout>
</template>

<style scoped>
form {
    display: grid;
    max-width: 620px;
    gap: 14px;
}
.row {
    display: flex;
    align-items: center;
    gap: 10px;
}
</style>

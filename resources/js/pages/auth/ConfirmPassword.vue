<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { useForm } from '@inertiajs/vue3';

const form = useForm({ password: '' });
const submit = () => form.post(route('password.confirm'), { onFinish: () => form.reset() });
</script>

<template>
    <AuthLayout title="Potvrď heslo" description="Ďalej je citlivá časť appky, preto ho treba zadať znova.">
        <form @submit.prevent="submit">
            <Field
                v-model="form.password"
                label="Heslo"
                type="password"
                required
                autofocus
                autocomplete="current-password"
                :error="form.errors.password"
            />
            <button type="submit" class="g-btn primary" :disabled="form.processing">Pokračovať</button>
        </form>
    </AuthLayout>
</template>

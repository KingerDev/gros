<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps<{ token: string; email: string }>();

const form = useForm({ token: props.token, email: props.email, password: '', password_confirmation: '' });
const submit = () => form.post(route('password.store'), { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <AuthLayout title="Nové heslo">
        <form @submit.prevent="submit">
            <Field v-model="form.email" label="E-mail" type="email" readonly autocomplete="username" :error="form.errors.email" />
            <Field
                v-model="form.password"
                label="Nové heslo"
                type="password"
                required
                autofocus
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
            <button type="submit" class="g-btn primary" :disabled="form.processing">{{ form.processing ? 'Ukladám…' : 'Nastaviť heslo' }}</button>
        </form>
    </AuthLayout>
</template>

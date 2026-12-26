<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';

defineProps<{ status?: string }>();

const form = useForm({ email: '' });
const submit = () => form.post(route('password.email'));
</script>

<template>
    <AuthLayout title="Zabudnuté heslo" description="Pošleme ti odkaz, cez ktorý si nastavíš nové." :status="status">
        <form @submit.prevent="submit">
            <Field v-model="form.email" label="E-mail" type="email" required autofocus autocomplete="username" :error="form.errors.email" />
            <button type="submit" class="g-btn primary" :disabled="form.processing">{{ form.processing ? 'Posielam…' : 'Poslať odkaz' }}</button>
        </form>
        <template #footer><Link :href="route('login')" class="g-textlink">Späť na prihlásenie</Link></template>
    </AuthLayout>
</template>

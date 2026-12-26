<script setup lang="ts">
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';

defineProps<{ status?: string }>();

const form = useForm({});
const submit = () => form.post(route('verification.send'));
</script>

<template>
    <AuthLayout
        title="Over si e-mail"
        description="Poslali sme ti odkaz, stačí naň kliknúť."
        :status="status === 'verification-link-sent' ? 'Nový odkaz je na ceste.' : undefined"
    >
        <form @submit.prevent="submit">
            <button type="submit" class="g-btn primary" :disabled="form.processing">Poslať odkaz znova</button>
        </form>
        <template #footer><Link :href="route('logout')" method="post" as="button" class="g-textlink">Odhlásiť sa</Link></template>
    </AuthLayout>
</template>

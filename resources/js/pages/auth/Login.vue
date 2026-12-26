<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';

defineProps<{ status?: string; canResetPassword: boolean }>();

const form = useForm({ email: '', password: '', remember: false });
const submit = () => form.post(route('login'), { onFinish: () => form.reset('password') });
</script>

<template>
    <AuthLayout title="Vitaj späť" :status="status">
        <form @submit.prevent="submit">
            <Field v-model="form.email" label="E-mail" type="email" required autofocus autocomplete="username" :error="form.errors.email" />
            <Field v-model="form.password" label="Heslo" type="password" required autocomplete="current-password" :error="form.errors.password">
                <template v-if="canResetPassword" #aside>
                    <Link :href="route('password.request')" class="g-textlink">Zabudnuté heslo</Link>
                </template>
            </Field>
            <label class="remember"><input v-model="form.remember" type="checkbox" /> Zostať na tomto zariadení</label>
            <button type="submit" class="g-btn primary" :disabled="form.processing">{{ form.processing ? 'Prihlasujem…' : 'Prihlásiť sa' }}</button>
        </form>
        <template #footer>Nemáš účet? <Link :href="route('register')" class="g-textlink">Vytvoriť účet</Link></template>
    </AuthLayout>
</template>

<style scoped>
.remember {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 14px;
    color: var(--g-ink-2);
    cursor: pointer;
}
.remember input {
    width: 18px;
    height: 18px;
    border-radius: 5px;
    accent-color: var(--g-primary);
}
</style>

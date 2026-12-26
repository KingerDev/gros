<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';

const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });
const submit = () => form.post(route('register'), { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <AuthLayout title="Založ si Groš" description="Stačí e-mail a heslo, účty si pridáš potom.">
        <form @submit.prevent="submit">
            <Field v-model="form.name" label="Meno" type="text" required autofocus autocomplete="name" :error="form.errors.name" />
            <Field v-model="form.email" label="E-mail" type="email" required autocomplete="username" :error="form.errors.email" />
            <Field v-model="form.password" label="Heslo" type="password" required autocomplete="new-password" :error="form.errors.password" />
            <Field
                v-model="form.password_confirmation"
                label="Heslo ešte raz"
                type="password"
                required
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
            />
            <button type="submit" class="g-btn primary" :disabled="form.processing">{{ form.processing ? 'Zakladám…' : 'Vytvoriť účet' }}</button>
        </form>
        <template #footer>Účet už máš? <Link :href="route('login')" class="g-textlink">Prihlásiť sa</Link></template>
    </AuthLayout>
</template>

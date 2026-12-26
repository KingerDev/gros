<script setup lang="ts">
import Field from '@/components/gros/Field.vue';
import GrosLayout from '@/layouts/GrosLayout.vue';
import type { SharedData, User } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';

defineProps<{ mustVerifyEmail: boolean; hasPassword: boolean; status?: string }>();

const user = usePage<SharedData>().props.auth.user as User;
const form = useForm({ name: user.name, email: user.email });
const save = () => form.patch(route('profile.update'), { preserveScroll: true });

const leaving = ref(false);
const password = ref<InstanceType<typeof Field> | null>(null);
const removal = useForm({ password: '' });
function openRemoval() {
    leaving.value = true;
    void nextTick(() => password.value?.focus());
}
function closeRemoval() {
    leaving.value = false;
    removal.reset();
    removal.clearErrors();
}
const remove = () =>
    removal.delete(route('profile.destroy'), {
        preserveScroll: true,
        onError: () => password.value?.focus(),
        onFinish: () => removal.reset(),
    });
</script>

<template>
    <Head title="Profil" />
    <GrosLayout title="Profil" subtitle="Meno, e-mail a účet">
        <div class="g-page gros-rise narrow">
            <form class="g-card" @submit.prevent="save">
                <h2 class="g-h2">Kto si</h2>
                <Field v-model="form.name" label="Meno" type="text" required autocomplete="name" :error="form.errors.name" />
                <Field v-model="form.email" label="E-mail" type="email" required autocomplete="username" :error="form.errors.email" />
                <p v-if="mustVerifyEmail && !user.email_verified_at" class="g-note g-warn">
                    E-mail ešte nie je overený.
                    <Link :href="route('verification.send')" method="post" as="button" class="g-textlink">Poslať odkaz znova</Link>
                    <template v-if="status === 'verification-link-sent'"> Odkaz je na ceste.</template>
                </p>
                <div class="row">
                    <button type="submit" class="g-btn primary" :disabled="form.processing || !form.isDirty">Uložiť</button>
                    <span v-if="form.recentlySuccessful" class="g-note g-good" role="status">Uložené</span>
                </div>
            </form>

            <section class="g-card">
                <h2 class="g-h2">Odhlásenie</h2>
                <p class="g-note">Na tomto zariadení. Dáta ostanú, ako sú.</p>
                <div class="row"><Link href="/logout" method="post" as="button" class="g-btn">Odhlásiť sa</Link></div>
            </section>

            <section class="g-card">
                <h2 class="g-h2">Zmazanie účtu</h2>
                <p class="g-note">Zmažú sa všetky transakcie, investície, doklady aj nastavenia. Vrátiť sa to nedá.</p>
                <p v-if="!hasPassword" class="g-note">
                    Účet používa prihlásenie cez Apple. Na zmazanie cez web si najprv
                    <Link href="/settings/password" class="g-textlink">nastav heslo</Link>.
                </p>
                <div v-else-if="!leaving" class="row"><button type="button" class="g-btn g-bad" @click="openRemoval">Zmazať účet</button></div>
                <form v-else @submit.prevent="remove">
                    <Field
                        ref="password"
                        v-model="removal.password"
                        label="Potvrď heslom"
                        type="password"
                        required
                        autocomplete="current-password"
                        :error="removal.errors.password"
                    />
                    <div class="row">
                        <button type="submit" class="g-btn danger" :disabled="removal.processing || !removal.password">Natrvalo zmazať účet</button>
                        <button type="button" class="g-btn" @click="closeRemoval">Nechať</button>
                    </div>
                </form>
            </section>
        </div>
    </GrosLayout>
</template>

<style scoped>
.narrow {
    display: grid;
    gap: 14px;
    max-width: 620px;
}
form,
section {
    display: grid;
    gap: 14px;
}
section > .g-note {
    margin-top: -8px;
}
.row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.danger {
    background: var(--g-bad-fill);
    color: #fff;
}
</style>

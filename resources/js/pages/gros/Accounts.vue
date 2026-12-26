<script setup lang="ts">
import AccountModal from '@/components/gros/AccountModal.vue';
import AddButton from '@/components/gros/AddButton.vue';
import Sparkline from '@/components/gros/Sparkline.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { Pencil } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Account {
    id: number;
    name: string;
    type: string;
    balance: number | string;
    color: string;
}

const props = defineProps<{
    accounts: Account[];
    total: number;
    /** Zostatky účtu za posledných 12 týždňov, posledný je dnešný. */
    history: Record<number, number[]>;
}>();

const { eur, eurS, num, inkOf, tintOf } = useGros();

const modalOpen = ref(false);
const editAccount = ref<Account | null>(null);
const active = ref<number | null>(null);

function openNew() {
    editAccount.value = null;
    modalOpen.value = true;
}
function openEdit(a: Account) {
    editAccount.value = a;
    modalOpen.value = true;
}

/** Zmena za 4 týždne z histórie. */
function change(id: number): number {
    const h = props.history[id] ?? [];
    return h.length > 4 ? h[h.length - 1] - h[h.length - 5] : 0;
}
const totalChange = computed(() => props.accounts.reduce((s, a) => s + change(a.id), 0));
const signed = (n: number) => (n > 0 ? '+' : n < 0 ? '−' : '') + eur(n);

/** Podiely sa počítajú z kladných zostatkov; účet v mínuse v celku podiel nemá. */
const positive = computed(() => props.accounts.reduce((s, a) => s + Math.max(0, Number(a.balance)), 0));
const share = (a: Account) => (positive.value > 0 ? (Math.max(0, Number(a.balance)) / positive.value) * 100 : 0);
const parts = computed(() => props.accounts.filter((a) => share(a) > 0));
</script>

<template>
    <Head title="Účty" />
    <GrosLayout title="Účty" subtitle="Kde peniaze ležia a ako sa hýbu">
        <template #action>
            <AddButton label="Pridať účet" @click="openNew" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!accounts.length" class="g-card g-empty">
                <strong>Zatiaľ tu nie je žiadny účet</strong>
                <p>Pridaj bežný účet, sporenie alebo hotovosť v peňaženke. Transakcie im potom menia zostatok samy.</p>
                <button type="button" class="g-btn primary" @click="openNew">Pridať účet</button>
            </div>

            <template v-else>
                <section class="g-card">
                    <p class="g-lead">Spolu na účtoch</p>
                    <p class="g-hero">{{ eurS(total) }}</p>
                    <p class="g-note">
                        <span :class="totalChange < 0 ? 'g-bad' : 'g-good'">{{ signed(totalChange) }}</span> za posledné 4 týždne
                    </p>
                    <div v-if="parts.length > 1" class="split" @mouseleave="active = null">
                        <span
                            v-for="a in parts"
                            :key="a.id"
                            :style="{ flexGrow: share(a), background: a.color }"
                            :class="{ dim: active !== null && active !== a.id }"
                            :title="`${a.name}: ${num(share(a))} %`"
                            @mouseenter="active = a.id"
                        ></span>
                    </div>
                </section>

                <div class="cards" @mouseleave="active = null">
                    <article
                        v-for="a in accounts"
                        :key="a.id"
                        class="g-card account"
                        :class="{ dim: active !== null && active !== a.id }"
                        @mouseenter="active = a.id"
                    >
                        <div class="who">
                            <span class="g-avatar" :style="{ background: tintOf(a.color), color: inkOf(a.color) }">{{ a.name[0] }}</span>
                            <div class="grow">
                                <h2>
                                    <Link :href="`/accounts/${a.id}`">{{ a.name }}</Link>
                                </h2>
                                <p class="g-note">{{ a.type }}</p>
                            </div>
                            <button type="button" class="g-icon-btn edit" :aria-label="`Upraviť účet ${a.name}`" title="Upraviť" @click="openEdit(a)">
                                <Pencil :size="15" :stroke-width="2.1" />
                            </button>
                        </div>
                        <Sparkline v-if="history[a.id]" class="line" :values="history[a.id]" :color="inkOf(a.color)" :height="46" />
                        <p class="g-figure" :class="{ 'g-bad': Number(a.balance) < 0 }">{{ eurS(Number(a.balance)) }}</p>
                        <p class="g-note foot">
                            <span>{{ change(a.id) ? `${signed(change(a.id))} za 4 týždne` : 'Bez pohybu za 4 týždne' }}</span>
                            <span v-if="parts.length > 1 && share(a) > 0">{{ num(share(a)) }} %</span>
                        </p>
                    </article>
                </div>
            </template>
        </div>

        <AccountModal v-if="modalOpen" :account="editAccount" @close="modalOpen = false" />
    </GrosLayout>
</template>

<style scoped>
.split {
    display: flex;
    gap: 3px;
    height: 12px;
    margin-top: 20px;
}
.split span {
    min-width: 4px;
    border-radius: 4px;
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.45;
}
.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(290px, 100%), 1fr));
    gap: 14px;
    margin-top: 14px;
}
.account {
    position: relative;
    transition: opacity 0.15s;
}
.who {
    display: flex;
    align-items: center;
    gap: 12px;
}
.grow {
    flex: 1;
    min-width: 0;
}
h2 {
    font-size: 15px;
    font-weight: 600;
}
/* celá karta otvára účet, ceruzka ostáva nad odkazom */
h2 a::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: 20px;
}
.edit {
    position: relative;
    z-index: 1;
}
.line {
    margin: 18px 0 14px;
}
.foot {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    margin-top: 3px;
}
</style>

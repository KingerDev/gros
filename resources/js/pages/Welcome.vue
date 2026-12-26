<script setup lang="ts">
import GrosCoin from '@/components/gros/GrosCoin.vue';
import GrosMark from '@/components/gros/GrosMark.vue';
import '@/composables/useTone';
import type { CoinFaces } from '@/lib/coin';
import { Head, Link } from '@inertiajs/vue3';

const now = new Date();
const faces: CoinFaces = {
    front: {
        value: 'GROŠ',
        unit: String(now.getFullYear()),
        top: 'KOĽKO DNES MÔŽEŠ MINÚŤ',
        bottom: 'A KAM TO IDE',
        days: new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate(),
        today: now.getDate(),
    },
    back: { value: '1 €', unit: 'ZA KAŽDÝM GROŠOM', top: 'KTO SI GROŠ NEVÁŽI', bottom: 'EURA NIE JE HODEN', spent: 0.38 },
};
</script>

<template>
    <Head title="Osobné financie" />
    <main>
        <header>
            <span class="brand font-display"><GrosMark :size="34" /> Groš</span>
            <Link :href="route('login')" class="g-btn">Prihlásiť sa</Link>
        </header>

        <section class="gros-rise">
            <div class="coin"><GrosCoin :faces="faces" accent="#6c5ce7" label="Minca Groš, kliknutím ju otočíš" /></div>
            <div>
                <h1 class="font-display">Maj prehľad o každom groši</h1>
                <p>
                    Účty, rozpočty, bločky, investície aj dôchodok na jednom mieste. Každý deň vieš, koľko môžeš minúť, a pri každej veľkej kúpe, čo
                    ťa naozaj stojí.
                </p>
                <div class="actions">
                    <Link :href="route('register')" class="g-btn primary">Vytvoriť účet</Link>
                    <Link :href="route('login')" class="g-btn">Už účet mám</Link>
                </div>
            </div>
        </section>

        <footer class="g-note">
            <a href="/privacy">Súkromie</a>
            <a href="/support">Podpora</a>
        </footer>
    </main>
</template>

<style scoped>
main {
    display: flex;
    min-height: 100dvh;
    flex-direction: column;
    padding: 22px clamp(18px, 5vw, 64px);
    background: var(--g-bg);
    color: var(--g-ink);
}
header,
footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
footer {
    justify-content: flex-start;
    gap: 20px;
}
footer a:hover {
    color: var(--g-ink);
}
.brand {
    display: flex;
    align-items: center;
    gap: 11px;
    font-size: 23px;
    font-weight: 700;
    letter-spacing: -0.5px;
}
section {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    align-items: center;
    gap: clamp(28px, 6vw, 90px);
    max-width: 1120px;
    width: 100%;
    margin: 0 auto;
    padding: 32px 0;
}
.coin {
    width: min(100%, 460px);
    justify-self: end;
}
h1 {
    font-size: clamp(36px, 5.4vw, 66px);
    font-weight: 700;
    line-height: 1.02;
    letter-spacing: -2px;
    text-wrap: balance;
}
section p {
    max-width: 46ch;
    margin: 20px 0 28px;
    font-size: 17px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}
.actions .g-btn {
    height: 50px;
    padding: 0 22px;
    font-size: 15.5px;
}
@media (max-width: 760px) {
    section {
        grid-template-columns: 1fr;
        align-content: center;
        gap: 22px;
        text-align: center;
    }
    .coin {
        width: min(66vw, 280px);
        justify-self: center;
    }
    section p {
        margin-inline: auto;
        font-size: 16px;
    }
    .actions {
        justify-content: center;
    }
}
</style>

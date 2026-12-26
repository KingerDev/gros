<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import EventModal from '@/components/gros/EventModal.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { parseDay, today as todayIso } from '@/lib/days';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface EventRow {
    id: number;
    name: string;
    starts_on: string;
    ends_on: string;
    days: number;
    budget: number | null;
    color: string;
    icon: string | null;
    note: string | null;
    total: number;
    count: number;
    per_day: number;
}

const props = defineProps<{ events: EventRow[] }>();

const { eur, formatRange, inkOf, tintOf } = useGros();

const showModal = ref(false);
const active = ref<number | null>(null);
const today = todayIso();
const MONTHS = ['jan', 'feb', 'mar', 'apr', 'máj', 'jún', 'júl', 'aug', 'sep', 'okt', 'nov', 'dec'];

/** Poloha dňa v roku, 0 až 100 %. */
function place(iso: string, year: number): number {
    const start = new Date(year, 0, 1).getTime();
    return Math.max(0, Math.min(100, ((parseDay(iso).getTime() - start) / (new Date(year + 1, 0, 1).getTime() - start)) * 100));
}

/** Roky začiatku udalosti: koľko ročne ide na dovolenky a spol. */
const years = computed(() => {
    const m = new Map<number, EventRow[]>();
    for (const e of props.events) {
        const y = Number(e.starts_on.slice(0, 4));
        m.set(y, [...(m.get(y) ?? []), e]);
    }
    return [...m.entries()]
        .sort((a, b) => b[0] - a[0])
        .map(([year, list]) => ({
            year,
            list,
            total: list.reduce((s, e) => s + e.total, 0),
            strip: list.map((e) => ({ ...e, left: place(e.starts_on, year), width: place(e.ends_on, year) - place(e.starts_on, year) + 100 / 365 })),
            now: Number(today.slice(0, 4)) === year ? place(today, year) : null,
        }));
});

function status(e: EventRow): string | null {
    if (e.starts_on > today) return 'Plánovaná';
    if (e.ends_on >= today) return 'Práve prebieha';
    return null;
}
const dayWord = (n: number) => (n === 1 ? 'deň' : n < 5 ? 'dni' : 'dní');
</script>

<template>
    <Head title="Udalosti" />
    <GrosLayout title="Udalosti" subtitle="Dovolenky, svadby a iné veci, ktoré nie sú bežný mesiac">
        <template #action>
            <AddButton label="Nová udalosť" @click="showModal = true" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!events.length" class="g-card g-empty">
                <strong>Čo ťa stála posledná dovolenka?</strong>
                <p>Vytvor udalosť, zadaj dni a Groš ponúkne výdavky z toho obdobia. Letenky zaplatené vopred k nej pridáš tiež.</p>
                <button type="button" class="g-btn primary" @click="showModal = true">Nová udalosť</button>
            </div>

            <section v-for="y in years" :key="y.year" class="g-card year">
                <div class="head">
                    <h2 class="g-hero">{{ y.year }}</h2>
                    <p class="g-figure">{{ eur(y.total) }}</p>
                </div>

                <div class="strip" aria-hidden="true">
                    <span v-for="(m, i) in MONTHS" :key="m" class="month" :style="{ left: (i / 12) * 100 + '%' }">{{ m }}</span>
                    <i v-if="y.now !== null" class="now" :style="{ left: y.now + '%' }"></i>
                    <Link
                        v-for="e in y.strip"
                        :key="e.id"
                        :href="`/events/${e.id}`"
                        tabindex="-1"
                        class="block"
                        :class="{ dim: active !== null && active !== e.id }"
                        :style="{ left: e.left + '%', width: e.width + '%', background: e.color }"
                        :title="`${e.name}, ${formatRange(e.starts_on, e.ends_on)}`"
                        @mouseenter="active = e.id"
                        @mouseleave="active = null"
                    ></Link>
                </div>

                <div class="list">
                    <Link
                        v-for="e in y.list"
                        :key="e.id"
                        :href="`/events/${e.id}`"
                        class="g-row"
                        :class="{ dim: active !== null && active !== e.id }"
                        @mouseenter="active = e.id"
                        @mouseleave="active = null"
                    >
                        <span class="g-avatar" :style="{ background: tintOf(e.color), color: inkOf(e.color) }">{{ e.icon || e.name[0] }}</span>
                        <span class="grow">
                            <span class="name">{{ e.name }}</span>
                            <span v-if="status(e)" class="g-pill">{{ status(e) }}</span>
                            <span class="sub">{{ formatRange(e.starts_on, e.ends_on) }}, {{ e.days }} {{ dayWord(e.days) }}</span>
                            <span v-if="e.budget" class="track"
                                ><i
                                    :style="{
                                        width: Math.min(100, (e.total / e.budget) * 100) + '%',
                                        background: e.total > e.budget ? 'var(--g-bad-fill)' : 'var(--g-accent)',
                                    }"
                                ></i
                            ></span>
                        </span>
                        <span class="money">
                            <span class="sum">{{ eur(e.total) }}</span>
                            <span v-if="e.budget" class="sub" :class="{ 'g-bad': e.total > e.budget }">{{
                                e.total > e.budget ? `o ${eur(e.total - e.budget)} nad rozpočet` : `z ${eur(e.budget)}`
                            }}</span>
                            <span v-else-if="e.count" class="sub">{{ eur(e.per_day) }} na deň</span>
                            <span v-else class="sub">zatiaľ bez výdavkov</span>
                        </span>
                    </Link>
                </div>
            </section>

            <p v-if="events.length" class="g-note foot">
                Výdavky udalosti ostávajú vo svojich kategóriách aj v súčtoch. Do priemerov, rezervy, dôchodku a mesačných rozpočtov nevstupujú, lebo
                sa nebudú opakovať.
            </p>
        </div>

        <EventModal v-if="showModal" @close="showModal = false" />
    </GrosLayout>
</template>

<style scoped>
.year + .year {
    margin-top: 14px;
}
.head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 14px;
}
.head .g-hero {
    font-size: 30px;
}
.strip {
    position: relative;
    height: 48px;
    margin: 16px 0 8px;
    border-bottom: 1px solid var(--g-line-2);
}
.month {
    position: absolute;
    top: 0;
    bottom: 0;
    padding-left: 5px;
    border-left: 1px solid var(--g-line);
    font-size: 11px;
    color: var(--g-ink-3);
}
.now {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 1.5px;
    background: var(--g-ink);
    opacity: 0.5;
}
.block {
    position: absolute;
    bottom: 5px;
    height: 18px;
    min-width: 8px;
    border-radius: 5px;
    transition: opacity 0.15s;
}
.list {
    margin: 0 -10px -8px;
}
.g-row {
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.4;
}
.g-row .sub {
    display: block;
}
.g-pill {
    margin-left: 8px;
}
.track {
    display: block;
    max-width: 340px;
    height: 6px;
    margin-top: 7px;
    border-radius: 3px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 3px;
}
.money {
    text-align: right;
}
.foot {
    margin: 14px 4px 0;
}
@container (max-width: 520px) {
    .month:nth-child(even) {
        font-size: 0;
    }
}
</style>

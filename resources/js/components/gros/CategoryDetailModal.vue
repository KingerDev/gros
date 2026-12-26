<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import { useGros } from '@/composables/useGros';
import { computed, onMounted, ref } from 'vue';

const props = defineProps<{ categoryId: number; name: string }>();
const emit = defineEmits<{ close: [] }>();

const { eur, catColor, catName, formatDate } = useGros();

interface Detail {
    monthly: { label: string; amount: number; current: boolean }[];
    top: { id: number; category_id: number | null; amount: number; note: string | null; date: string }[];
    total: number;
    count: number;
    avg: number;
    periodLabel: string;
    truncated: boolean;
    isGroup: boolean;
}
const data = ref<Detail | null>(null);
const loading = ref(true);

const color = computed(() => catColor(props.categoryId));
// Pri „Celé obdobie" nie je čo zvýrazňovať — všetky mesiace patria do výberu
const highlight = computed(() => !!data.value?.monthly.some((m) => m.current));
const months = computed(() =>
    (data.value?.monthly ?? []).map((m) => ({
        label: m.label,
        name: m.label,
        bars: [{ value: m.amount, color: !highlight.value || m.current ? color.value : 'var(--g-slate)', title: eur(m.amount) }],
    })),
);

onMounted(async () => {
    try {
        const r = await fetch(`/analytics/category?category_id=${props.categoryId}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        data.value = await r.json();
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <Modal wide :title="name" @close="emit('close')">
        <p v-if="loading" class="g-note wait">Načítavam…</p>
        <p v-else-if="!data" class="g-note wait">Kategóriu sa nepodarilo načítať.</p>
        <template v-else>
            <p class="g-lead">{{ data.periodLabel }}<template v-if="data.isGroup">, aj s podkategóriami</template></p>
            <p class="g-hero">{{ eur(data.total) }}</p>
            <p v-if="data.count" class="g-note">{{ data.count }}×, priemerne {{ eur(data.avg) }}</p>

            <MonthlyBars style="margin-top: 22px" :items="months" :height="150" :bar-max="30" />

            <div class="g-head" style="margin-top: 26px">
                <h2>Najväčšie výdavky</h2>
                <span v-if="data.truncated">prvých {{ data.top.length }}</span>
            </div>
            <div class="rows">
                <div v-for="t in data.top" :key="t.id" class="g-row">
                    <span class="grow">
                        <span class="name">{{ t.note || name }}</span>
                        <span class="sub">
                            {{ formatDate(t.date) }}<template v-if="data.isGroup && t.category_id">, {{ catName(t.category_id) }}</template>
                        </span>
                    </span>
                    <span class="sum">{{ eur(t.amount) }}</span>
                </div>
                <p v-if="!data.top.length" class="g-note" style="padding: 10px">V tomto období nič.</p>
            </div>
        </template>
    </Modal>
</template>

<style scoped>
.wait {
    padding: 40px 0;
    text-align: center;
}
.rows {
    margin: 6px -10px 0;
}
.grow > span {
    display: block;
}
</style>

<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import CategoryModal from '@/components/gros/CategoryModal.vue';
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import type { Category } from '@/lib/gros';
import { Head, router } from '@inertiajs/vue3';
import { Plus } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Group extends Category {
    children: Category[];
}

const props = defineProps<{ groups: Group[]; txnCounts: Record<number, number> }>();

const { inkOf, tintOf } = useGros();

/** Transakcie skupiny aj s jej podkategóriami. */
const used = (c: Category | Group): number =>
    (props.txnCounts[c.id] ?? 0) + ('children' in c ? c.children.reduce((s, x) => s + (props.txnCounts[x.id] ?? 0), 0) : 0);

const search = ref('');
const show = ref<'all' | 'used' | 'unused'>('all');
const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

const matches = (c: Category) =>
    fold(c.name).includes(fold(search.value.trim())) && (show.value === 'all' || (show.value === 'used') === used(c) > 0);
/** Skupina ostane, keď sedí ona alebo niektorá podkategória; najpoužívanejšie idú prvé. */
const visible = computed(() =>
    props.groups
        .map((g) => ({
            ...g,
            total: used(g),
            children: (search.value.trim() && fold(g.name).includes(fold(search.value.trim())) && show.value === 'all'
                ? [...g.children]
                : g.children.filter(matches)
            ).sort((a, b) => used(b) - used(a)),
        }))
        .filter((g) => g.children.length || matches(g))
        .sort((a, b) => b.total - a.total),
);
const sections = computed(() =>
    [
        { label: 'Výdavky', groups: visible.value.filter((g) => g.type === 'expense') },
        { label: 'Príjmy', groups: visible.value.filter((g) => g.type === 'income') },
    ].filter((s) => s.groups.length),
);
const unusedCount = computed(() => props.groups.flatMap((g) => g.children).filter((c) => !used(c)).length);

const modal = ref<{ mode: 'group' | 'child' | 'edit'; parent?: Category | null; category?: Category | null } | null>(null);

function del(c: Category) {
    router.delete(`/categories/${c.id}`, { preserveScroll: true });
}
function glyph(c: Category) {
    return c.icon || (c.name[0] ?? '?');
}
</script>

<template>
    <Head title="Kategórie" />
    <GrosLayout title="Kategórie" subtitle="Najpoužívanejšie sú hore, kliknutím kategóriu upravíš">
        <template #action>
            <AddButton label="Pridať skupinu" @click="modal = { mode: 'group' }" />
        </template>

        <div class="g-page gros-rise">
            <div class="bar">
                <input v-model="search" type="search" placeholder="Hľadať kategóriu" aria-label="Hľadať kategóriu" class="gros-input" />
                <div class="g-chips">
                    <button
                        v-for="o in [
                            { k: 'all', l: 'Všetky' },
                            { k: 'used', l: 'Používané' },
                            { k: 'unused', l: `Nepoužité (${unusedCount})` },
                        ] as const"
                        :key="o.k"
                        type="button"
                        class="g-chip"
                        :class="{ on: show === o.k }"
                        @click="show = o.k"
                    >
                        {{ o.l }}
                    </button>
                </div>
            </div>

            <section v-for="section in sections" :key="section.label">
                <h2 class="g-h2">{{ section.label }}</h2>
                <div class="columns">
                    <div v-for="g in section.groups" :key="g.id" class="g-card">
                        <div class="g-row click head" @click="modal = { mode: 'edit', category: g }">
                            <span class="g-avatar" :style="{ background: tintOf(g.color), color: inkOf(g.color) }">{{ glyph(g) }}</span>
                            <button type="button" class="name grow">{{ g.name }}</button>
                            <span class="tools" @click.stop>
                                <button
                                    type="button"
                                    class="g-icon-btn"
                                    :title="`Pridať podkategóriu do ${g.name}`"
                                    :aria-label="`Pridať podkategóriu do ${g.name}`"
                                    @click="modal = { mode: 'child', parent: g }"
                                >
                                    <Plus :size="16" :stroke-width="2.2" />
                                </button>
                                <ConfirmDelete :label="`Zmazať skupinu ${g.name}`" question="Aj s podkategóriami?" @confirm="del(g)" />
                            </span>
                            <span class="sub count">{{ g.total || '' }}</span>
                        </div>
                        <div
                            v-for="c in g.children"
                            :key="c.id"
                            class="g-row click child"
                            :class="{ idle: !used(c) }"
                            @click="modal = { mode: 'edit', category: c }"
                        >
                            <span class="icon">{{ glyph(c) }}</span>
                            <button type="button" class="grow">{{ c.name }}</button>
                            <span class="tools" @click.stop>
                                <ConfirmDelete
                                    :label="`Zmazať kategóriu ${c.name}`"
                                    :question="used(c) ? `${used(c)} transakcií ostane bez kategórie` : 'Naozaj zmazať?'"
                                    @confirm="del(c)"
                                />
                            </span>
                            <span class="sub count">{{ used(c) || '' }}</span>
                        </div>
                    </div>
                </div>
            </section>

            <div v-if="!sections.length" class="g-card g-empty">
                <strong>Nič tu nie je</strong>
                <p>{{ groups.length ? 'Skús iné slovo alebo zruš filter.' : 'Pridaj prvú skupinu, napríklad Jedlo alebo Bývanie.' }}</p>
            </div>
        </div>

        <CategoryModal v-if="modal" :mode="modal.mode" :parent="modal.parent" :category="modal.category" @close="modal = null" />
    </GrosLayout>
</template>

<style scoped>
.bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 22px;
}
.bar input {
    width: 260px;
    max-width: 100%;
    background: var(--g-card);
}
section + section {
    margin-top: 14px;
}
.columns {
    columns: 3 270px;
    column-gap: 14px;
    margin-top: 12px;
}
.columns .g-card {
    break-inside: avoid;
    margin-bottom: 14px;
    padding: 10px;
}
.g-row {
    padding: 8px 10px;
}
.child {
    min-height: 40px;
}
.child button.grow,
.head .name {
    text-align: left;
}
.icon {
    width: 42px;
    font-size: 17px;
    text-align: center;
}
.idle .icon {
    opacity: 0.55;
}
.idle button.grow {
    color: var(--g-ink-3);
}
.count {
    min-width: 26px;
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.tools {
    display: flex;
    gap: 2px;
}
@media (hover: hover) {
    .tools {
        opacity: 0;
    }
    .g-row:hover .tools,
    .g-row:focus-within .tools {
        opacity: 1;
    }
}
</style>

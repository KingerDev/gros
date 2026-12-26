<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import { useForm } from '@inertiajs/vue3';
import { nextTick, onMounted, ref } from 'vue';

const props = defineProps<{ transactionId: number; reason?: string | null }>();
const emit = defineEmits<{ close: [] }>();

const form = useForm({ excluded_from_analytics: true, exclusion_reason: props.reason ?? '' });

const input = ref<HTMLInputElement | null>(null);
onMounted(() => nextTick(() => input.value?.focus()));

// Najčastejšie dôvody na jedno klepnutie
const presets = ['Preplatené firmou', 'Vrátené peniaze', 'Jednorazová výnimka', 'Chyba / duplicita', 'Peniaze za niekoho iného'];

function submit() {
    if (!form.exclusion_reason.trim()) return;
    form.patch(`/transactions/${props.transactionId}/exclusion`, { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal title="Vylúčiť z analýzy" @close="emit('close')">
        <div
            style="
                margin-bottom: 18px;
                padding: 12px 14px;
                background: var(--g-warn-bg);
                border-radius: 12px;
                font-size: 12.5px;
                font-weight: 600;
                color: var(--g-warn);
                line-height: 1.5;
            "
        >
            Transakcia ostane v zozname aj v zostatku účtu, ale nebude sa rátať do analýz, prehľadu ani do rozpočtu svojej kategórie.
        </div>

        <label class="gros-label">Dôvod vylúčenia</label>
        <input
            ref="input"
            v-model="form.exclusion_reason"
            type="text"
            maxlength="191"
            placeholder="napr. Preplatené firmou"
            class="gros-input"
            @keyup.enter="submit"
        />
        <div v-if="form.errors.exclusion_reason" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 6px">
            Napíš dôvod vylúčenia.
        </div>

        <div style="display: flex; flex-wrap: wrap; gap: 7px; margin: 12px 0 24px">
            <button
                v-for="p in presets"
                :key="p"
                type="button"
                style="padding: 7px 11px; border-radius: 10px; background: var(--g-track); color: var(--g-ink-2); font-size: 12.5px; font-weight: 600"
                @click="form.exclusion_reason = p"
            >
                {{ p }}
            </button>
        </div>

        <div class="gros-actions">
            <button type="button" class="gros-submit alt" @click="emit('close')">Zrušiť</button>
            <button type="button" class="gros-submit" :disabled="form.processing || !form.exclusion_reason.trim()" @click="submit">Vylúčiť</button>
        </div>
    </Modal>
</template>

<script setup lang="ts">
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import Modal from '@/components/gros/Modal.vue';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

interface AccountEdit {
    id: number;
    name: string;
    type: string;
    balance: number | string;
}

const props = defineProps<{ account?: AccountEdit | null }>();
const emit = defineEmits<{ close: [] }>();

const editing = computed(() => !!props.account);
const BASE_TYPES = ['Bežný účet', 'Sporiaci účet', 'Karta', 'Peňaženka', 'Investičný účet'];
// vlastný typ (napr. z appky) musí byť vo výbere tiež, inak by pole vyzeralo prázdne
const types = props.account && !BASE_TYPES.includes(props.account.type) ? [props.account.type, ...BASE_TYPES] : BASE_TYPES;

const form = useForm({
    name: props.account?.name ?? '',
    type: props.account?.type ?? 'Bežný účet',
    balance: props.account ? String(props.account.balance).replace('.', ',') : '',
});

function submit() {
    form.transform((d) => ({ ...d, balance: parseFloat(String(d.balance).replace(/\s/g, '').replace(',', '.')) || 0 })).submit(
        editing.value ? 'put' : 'post',
        editing.value ? `/accounts/${props.account!.id}` : '/accounts',
        {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        },
    );
}

function destroy() {
    if (props.account) form.delete(`/accounts/${props.account.id}`, { onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :title="editing ? 'Upraviť účet' : 'Nový účet'" @close="emit('close')">
        <div style="margin-bottom: 16px">
            <label class="gros-label">Názov účtu</label>
            <input v-model="form.name" type="text" placeholder="napr. Bežný účet" class="gros-input" />
        </div>
        <div style="margin-bottom: 16px">
            <label class="gros-label">Typ</label>
            <select v-model="form.type" class="gros-select">
                <option v-for="t in types" :key="t" :value="t">{{ t }}</option>
            </select>
        </div>
        <label class="gros-label">Zostatok</label>
        <div class="gros-amount-wrap" style="margin-bottom: 24px">
            <input v-model="form.balance" type="text" inputmode="decimal" placeholder="0,00" class="gros-amount" />
            <span class="font-display" style="font-weight: 700; font-size: 22px; color: var(--g-ink-4)">€</span>
        </div>
        <div class="gros-actions">
            <ConfirmDelete v-if="editing" big question="Zmazať aj s transakciami?" @confirm="destroy" />
            <button type="button" class="gros-submit" :disabled="form.processing" @click="submit">
                {{ editing ? 'Uložiť zmeny' : 'Pridať účet' }}
            </button>
        </div>
    </Modal>
</template>

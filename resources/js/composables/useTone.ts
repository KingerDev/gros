import { useStorage } from '@vueuse/core';
import { watch } from 'vue';

export type Tone = 'dark' | 'light';

// Vzhľad celej appky — voľba sa pamätá v prehliadači. Úvodnú hodnotu nastaví už
// skript v app.blade.php, aby stránka pri načítaní neblikla v opačnej farbe.
const tone = useStorage<Tone>('gros_tone', 'dark');

watch(
    tone,
    (t) => {
        document.documentElement.dataset.tone = t;
        document.documentElement.classList.toggle('dark', t === 'dark');
    },
    { immediate: true },
);

export function useTone() {
    return { tone, toggleTone: () => (tone.value = tone.value === 'dark' ? 'light' : 'dark') };
}

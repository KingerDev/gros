import { ref } from 'vue';

// Príkazové pole (⌘K) je v layoute jedno pre celú appku; otvoriť ho môže ktorákoľvek stránka.
const open = ref(false);

export function useCommand() {
    return { open };
}

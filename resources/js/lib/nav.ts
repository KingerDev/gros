// Stránky appky rozdelené do štyroch oblastí. Desktop ich ukáže všetky pod
// nadpismi, mobil má oblasti v spodnej lište a stránky oblasti ako záložky.
import {
    ArrowRightLeft,
    CalendarClock,
    Car,
    ChartColumnBig,
    Gift,
    KeyRound,
    Landmark,
    LayoutGrid,
    PieChart,
    PiggyBank,
    Plane,
    ReceiptText,
    Scale,
    Settings,
    ShieldCheck,
    Sparkles,
    Tags,
    Telescope,
    TrendingUp,
    UserRound,
    Wallet,
} from 'lucide-vue-next';
import type { Component } from 'vue';

export interface NavItem {
    label: string;
    href: string;
    icon: Component;
    /** Čím ešte by to človek hľadal (príkazové pole ⌘K). */
    words?: string;
}

export interface NavArea {
    key: string;
    label: string;
    icon: Component;
    items: NavItem[];
}

export const AREAS: NavArea[] = [
    {
        key: 'overview',
        label: 'Prehľad',
        icon: LayoutGrid,
        items: [
            { label: 'Prehľad', href: '/dashboard', icon: LayoutGrid, words: 'domov imanie minca limit' },
            { label: 'Analýzy', href: '/analytics', icon: ChartColumnBig, words: 'grafy kategorie miera uspor vydavky statistika' },
            { label: 'Wrapped', href: '/wrapped', icon: Gift, words: 'rok zhrnutie pribeh ciele' },
            { label: 'Asistent', href: '/assistant', icon: Sparkles, words: 'claude opytat otazka ai' },
        ],
    },
    {
        key: 'money',
        label: 'Peniaze',
        icon: Wallet,
        items: [
            { label: 'Transakcie', href: '/transactions', icon: ArrowRightLeft, words: 'vydavky prijmy pohyby prevod' },
            { label: 'Účty', href: '/accounts', icon: Wallet, words: 'zostatok banka hotovost' },
            { label: 'Položky', href: '/items', icon: ReceiptText, words: 'blocky doklady nakup faktura' },
            { label: 'Udalosti', href: '/events', icon: Plane, words: 'dovolenka vylet svadba' },
            { label: 'Auto', href: '/car', icon: Car, words: 'vozidlo palivo lizing poistka servis naklady' },
        ],
    },
    {
        key: 'plan',
        label: 'Plán',
        icon: PieChart,
        items: [
            { label: 'Výhľad', href: '/outlook', icon: Telescope, words: 'ciele sporenie prijem buducnost zostatok dovolit skola' },
            { label: 'Rozpočty', href: '/budgets', icon: PieChart, words: 'limit kategorie' },
            { label: 'Predplatné', href: '/subscriptions', icon: CalendarClock, words: 'netflix spotify opakovane platby' },
            { label: 'Úvery', href: '/loans', icon: Landmark, words: 'dlh splatka hypoteka lizing pozicka' },
            { label: 'Rezerva', href: '/reserve', icon: ShieldCheck, words: 'nudzovy fond naraznik' },
        ],
    },
    {
        key: 'future',
        label: 'Budúcnosť',
        icon: TrendingUp,
        items: [
            { label: 'Investície', href: '/investments', icon: TrendingUp, words: 'portfolio etf akcie krypto bitcoin' },
            { label: 'Dôchodok', href: '/retirement', icon: PiggyBank, words: 'sloboda fire renta projekcia' },
            { label: 'Oplatí sa?', href: '/purchase', icon: Scale, words: 'nakup cena casu kalkulacka' },
        ],
    },
];

export const SETTINGS_AREA: NavArea = {
    key: 'settings',
    label: 'Nastavenia',
    icon: Settings,
    items: [
        { label: 'Vzhľad a plán', href: '/settings/preferences', icon: Settings, words: 'nastavenia farba tmavy svetly sukromny rezim prijem' },
        { label: 'Kategórie', href: '/categories', icon: Tags, words: 'podkategorie skupiny ikony' },
        { label: 'Profil', href: '/settings/profile', icon: UserRound, words: 'meno e-mail ucet zmazat' },
        { label: 'Heslo', href: '/settings/password', icon: KeyRound, words: 'zmena hesla' },
    ],
};

/** Stránka, na ktorej adresa leží (aj detail účtu či udalosti). */
export function isOn(path: string, href: string): boolean {
    return path === href || path.startsWith(href + '/');
}

export function areaOf(path: string): NavArea | null {
    return [...AREAS, SETTINGS_AREA].find((a) => a.items.some((i) => isOn(path, i.href))) ?? null;
}

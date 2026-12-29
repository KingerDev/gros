<?php

namespace App\Services\Assistant;

/**
 * Návod, ako do Groša zapisovať situácie, ktoré nie sú obyčajný nákup.
 *
 * Číta ho asistent, keď sa používateľ pýta, ako niečo zapísať alebo kam to
 * zaradiť. Popisuje len to, čo aplikácia naozaj robí — keď sa zmení správanie
 * alebo názov tlačidla, treba zmeniť aj tento text.
 */
class RecordingGuide
{
    /** Pravidlá, ktoré platia vždy — idú ku každej téme. */
    public const BASICS = <<<'TEXT'
        Výdavok je to, čo ho naozaj stálo, príjem to, o čo naozaj zbohatol. Peniaze, ktoré len zmenili miesto (prevod, pôžička, vklad do portfólia) alebo ním len prešli (niekto mu ich vrátil), nesmú vyzerať ako zárobok ani ako spotreba.
        Každý výdavok, príjem aj prevod mení zostatok účtu, aj keď je vylúčený z analýzy. Zapisuje sa dátum, keď sa peniaze na účte pohli.
        Nová transakcia: Transakcie → Pridať transakciu, hore sa volí Výdavok, Príjem alebo Prevod. Zapísanú transakciu upraví kliknutím na ňu. Ikony pri riadku, o ktorých sa píše v Transakciách, sú aj v detaile účtu (Účty → klik na účet).
        Čo aplikácia zapisuje sama (predplatné a splátky s vybraným účtom), nezapisuje aj ručne, inak to bude dvakrát.
        Poradie, v akom vyberať riešenie: najprv Vrátenie peňazí, Prevod alebo Úvery, ak na situáciu sedia. Vylúčiť z analýzy až vtedy, keď nesedí nič z toho.
        TEXT;

    /** Téma → postup. Názvy tém idú do popisu nástroja. */
    public const TOPICS = [
        'kategoria' => <<<'TEXT'
            Rozhoduje, na čo peniaze boli, nie kde zaplatil. Keď podobnú vec už niekam dával, patrí tam znova, inak sa rozbije porovnanie medzi mesiacmi.
            Nákup, v ktorom sú veci z viacerých kategórií (objednávka z Alzy, veľký nákup v drogérii), rieši téma zmiesany_nakup.
            Výdavok z dovolenky má bežnú kategóriu (reštaurácia, doprava…) a navyše Udalosť.
            Ak nesedí žiadna kategória a vec sa bude opakovať, novú pridá v Nastavenia → Kategórie. Kvôli jednej platbe sa nová neoplatí.
            TEXT,
        'zmiesany_nakup' => <<<'TEXT'
            Jedna platba za veci z viacerých kategórií, napr. objednávka z e-shopu s elektronikou, drogériou a darčekom. Zapíše sa raz, celou sumou, a rozdelí sa na časti. Rozpisovať to do poznámky netreba, z poznámky sa nič nespočíta.
            Nový výdavok: v okne transakcie pri kategórii „Rozdeliť na viac kategórií". Zapísaný výdavok: v Transakciách ikona „Rozdeliť na kategórie" (na mobile pod troma bodkami).
            - S dokladom („Nahrať bloček alebo faktúru"): položky sa vypíšu a každá dostane navrhnutú kategóriu. Opraví len to, čo nesedí. Že je niečo darček, z faktúry nevidno, tú položku prepne na kategóriu darčekov ručne. Doprava, zľavy a zálohy sa pripočítajú k najväčšej časti.
            - Bez dokladu: zadá sumy častí, prvá si sama berie zvyšok.
            Každá časť sa ráta vo svojej kategórii aj rozpočte, v zozname ostáva jeden riadok a zostatok účtu sa nemení. Do poznámky patrí len obchod.
            Kvôli pár eurám sa deliť neoplatí: drobnosť nechá v kategórii, kam patrí väčšina.
            Keď sa niečo z objednávky vráti, vo „Vrátenie peňazí" vyberie časť, z ktorej to bolo.
            Rozdeliť sa dá len výdavok, nie príjem, prevod ani platba, ktorú zapísala aplikácia sama. „Nerozdeľovať" z častí spraví znova jeden výdavok.
            TEXT,
        'preplatene_niekym' => <<<'TEXT'
            Platí, keď mu niekto prispel na konkrétny výdavok alebo ho preplatil: rodič, kamarát za spoločnú večeru, firma, poisťovňa.
            Výdavok zapíše v plnej sume. Peniaze, ktoré na to prišli, sa s ním spoja ako Vrátenie peňazí: v Transakciách pri výdavku ikona „Vrátenie peňazí" (na mobile pod troma bodkami).
            - Príjem ešte nemá zapísaný: záložka „Nové vrátenie". Peniaze sa pripíšu na účet, už ich nezapisuje druhýkrát.
            - Príjem už má zapísaný: záložka „Spárovať príjem". Ponúka len príjmy z obdobia zvoleného hore na stránke, takže treba zvoliť obdobie, v ktorom je výdavok aj príjem.
            Výdavok sa zníži v mesiaci a kategórii nákupu a príjem sa prestane rátať ako zárobok. Vylúčiť z analýzy ani jednu stranu netreba.
            Vrátiť sa dá najviac toľko, koľko výdavok stál, a jeden príjem sa páruje s jedným výdavkom. Ak prišlo viac alebo to bolo na viac nákupov, rozdelí príjem na viac transakcií a každú spáruje zvlášť; čo zvýši, je dar.
            Ak peniaze prišli skôr než výdavok, zapíše ich ako príjem a spáruje, keď výdavok zapíše.
            Dar bez účelu je obyčajný príjem v kategórii na dary.
            TEXT,
        'vrateny_tovar' => <<<'TEXT'
            Vrátený tovar, reklamácia, vrátená kaucia: pri pôvodnom výdavku „Vrátenie peňazí" → „Nové vrátenie", alebo „Spárovať príjem", ak už príjem zapísal. Ak je pri nákupe bloček, dá sa označiť, ktoré položky vrátil.
            Preplatok na dani alebo energiách, ktorý sa nedá priradiť k jednej platbe, je príjem v kategórii na vratky.
            TEXT,
        'vyplata' => <<<'TEXT'
            Výplata je príjem v deň, keď prišla na účet.
            Ak sa z nej strháva splátka úveru (napr. auto cez firmu), v Úveroch má mať úver zapnuté „Strháva sa z výplaty" a vybraný účet. Výplatu potom zapisuje celú, pred strhnutím. Splátku zapíše aplikácia sama v ten istý deň, ručne ju nezapisuje. Zostatok účtu tak sedí so skutočnosťou.
            TEXT,
        'ocakavany_prijem' => <<<'TEXT'
            Budúci príjem sa nezapisuje ako transakcia. Vo Výhľade v časti „Koľko príde" klikne na mesiac a prepíše sumu.
            Zadáva sa celý mesiac spolu, teda výplata aj všetko ostatné, čo má prísť (výživné, brigáda). Výplata pred strhnutím splátky. „Vrátiť odhad" vráti výpočet aplikácie.
            TEXT,
        'pozicane_peniaze' => <<<'TEXT'
            Požičal si (dlží on): Príjem v kategórii na pôžičky (v základe „Pôžičky, prenájom", tá sa do príjmov neráta) a v Úveroch nový úver „Dlžím". Splátky s vybraným účtom zapisuje aplikácia sama, bez účtu ich zapisuje ručne a zostatok úveru si upraví.
            Požičal niekomu: Výdavok vylúčený z analýzy s dôvodom a v Úveroch nový úver „Požičal som". Požičané peniaze sa do čistého imania nerátajú, takže imanie klesne a po vrátení zasa stúpne.
            Keď mu ich vracajú: ak má úver vybraný účet, príjem zapíše aplikácia v deň termínu sama, či peniaze prišli alebo nie. Formulár účet predvyplní, preto pri neistom termíne treba prepnúť na „Bez automatickej splátky" a do „Termín vrátenia" dať odhad: príjem zapíše do kategórie na pôžičky a zostatok úveru zníži, keď peniaze naozaj prídu.
            TEXT,
        'velky_nakup' => <<<'TEXT'
            Akontácia, zubár, notebook: obyčajný výdavok vo svojej kategórii, nevylučuje sa, lebo tie peniaze naozaj minul.
            Do budúcna sa neprenáša: výdavky od 200 €, ktoré vyskočili vysoko nad bežný mesiac kategórie, berú Výhľad aj Rezerva ako jednorazové. Ak sa niečo z nich zopakuje (ročná poistka), prepne to na „opakuje sa" vo Výhľade v časti „Čo sa už nezopakuje" alebo v Rezerve.
            Vec kúpená na úver: splátky a zostatok patria do Úverov, tam sa vypĺňa aj „Hodnota majetku dnes", aby čisté imanie nevyzeralo horšie, než je.
            Ak akontáciu vylúči z analýzy, musí vylúčiť aj peniaze, ktoré na ňu prišli, inak ostane príjem bez výdavku.
            TEXT,
        'prevod_a_hotovost' => <<<'TEXT'
            Presun medzi vlastnými účtami, odloženie na sporiaci účet aj výber z bankomatu do peňaženky je Prevod. Neráta sa ako príjem ani výdavok. Hotovosť musí mať vlastný účet na stránke Účty; ak ho nemá, zapisuje rovno to, čo za ňu kúpil.
            Stravná karta a iné peniaze mimo banky majú tiež vlastný účet: dobitie od zamestnávateľa je príjem naň, platby kartou sú výdavky z neho.
            Keď zostatok nesedí, najprv hľadá chýbajúcu alebo dvojitú transakciu. Ak sa rozdiel nenájde, zapíše ho ako príjem alebo výdavok vylúčený z analýzy, alebo opraví Zostatok pri účte.
            TEXT,
        'investicie' => <<<'TEXT'
            Vklad má dve časti: Výdavok z účtu v kategórii zo skupiny Investície (neráta sa ako spotreba) a na stránke Investície pri pozícii nákup s počtom kusov a cenou. Nákup v Investíciách sám peniaze z účtu neodpočíta.
            Predaj: v Investíciách predaj a na účet Príjem vylúčený z analýzy, lebo je to presun, nie zárobok. Dividendy a úroky sú príjem v kategórii na úroky a dividendy.
            TEXT,
        'pravidelne_platby' => <<<'TEXT'
            Predplatné, poistka, nájom v rovnakej sume: stránka Predplatné, cyklus mesačný alebo ročný. S vybraným účtom platbu zapíše aplikácia sama v deň platby. Výhľad s ňou potom ráta dopredu.
            Úver a lízing patria do Úverov, nie do Predplatného.
            TEXT,
        'dovolenka_a_udalosti' => <<<'TEXT'
            Dovolenka, svadba, sťahovanie: v Udalostiach vytvorí udalosť s dátumami a prípadne rozpočtom. Výdavky k nej priradí v poli Udalosť pri transakcii, alebo naraz cez Transakcie → Vybrať. Patrí tam aj letenka kúpená dávno vopred.
            Kategória pri nich ostáva bežná. Do rozpočtov kategórií a priemerov sa nerátajú, do celkových výdavkov áno. S rozpočtom plánovanej udalosti ráta aj Výhľad.
            Ak za niektoré veci platil aj za druhých a oni mu to poslali, je to preplatené niekým.
            TEXT,
        'sporenie_a_ciele' => <<<'TEXT'
            Cieľ sa vytvára vo Výhľade cez „Pridať cieľ". Keď prídu peniaze, vo Výhľade „Prišli peniaze, rozdeliť na ciele" zapíše, koľko z nich odkladá. Je to len poznámka, koľko z peňazí na účtoch patrí cieľu, zostatok účtu sa nezmení.
            Ak peniaze naozaj presúva na iný účet, zapíše navyše Prevod.
            TEXT,
        'vylucit_z_analyzy' => <<<'TEXT'
            Vylúčená transakcia ostane v zozname aj v zostatku účtu, ale neráta sa do analýz, prehľadu, rozpočtov, Výhľadu ani Rezervy. V Transakciách ikona „Vylúčiť z analýzy", treba napísať dôvod.
            Patrí sem to, čo nie je jeho výdavok ani príjem a nesedí naň vrátenie, prevod ani úver. Keď vylúči jednu stranu (peniaze, ktoré prišli na niečo), vylúči aj druhú (za čo ich minul).
            Nepatrí sem duplicita: tá by ďalej kazila zostatok účtu, treba ju zmazať. Ani veľký nákup, ktorý len kazí graf.
            TEXT,
        'predaj_veci' => <<<'TEXT'
            Predaná vec (bazár, staré auto) je príjem v kategórii na predaj. Ak predal vec, na ktorú má v Úveroch vyplnenú hodnotu majetku, treba ju tam upraviť.
            TEXT,
    ];

    /** Téma → ako ju pomenovať používateľovi. */
    public const LABELS = [
        'kategoria' => 'výber kategórie',
        'zmiesany_nakup' => 'nákup z viacerých kategórií',
        'preplatene_niekym' => 'preplatený výdavok',
        'vrateny_tovar' => 'vrátený tovar',
        'vyplata' => 'výplata',
        'ocakavany_prijem' => 'očakávaný príjem',
        'pozicane_peniaze' => 'požičané peniaze',
        'velky_nakup' => 'veľký nákup',
        'prevod_a_hotovost' => 'prevody a hotovosť',
        'investicie' => 'investície',
        'pravidelne_platby' => 'pravidelné platby',
        'dovolenka_a_udalosti' => 'udalosti',
        'sporenie_a_ciele' => 'ciele',
        'vylucit_z_analyzy' => 'vylúčenie z analýzy',
        'predaj_veci' => 'predaj veci',
    ];

    /**
     * Zásady a vybrané témy; bez platnej témy celý návod.
     *
     * @param  array<mixed>  $topics
     * @return array{basics: string, topics: array<string, string>}
     */
    public static function read(array $topics): array
    {
        $picked = array_intersect_key(self::TOPICS, array_flip(array_filter($topics, 'is_string')));

        return ['basics' => self::BASICS, 'topics' => $picked ?: self::TOPICS];
    }
}

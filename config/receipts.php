<?php

return [

    /*
    | Kam sa ukladajú nahraté bločky (PDF). Musí to byť súkromný disk —
    | súbory sa von dostanú len cez ReceiptController@file po kontrole vlastníka.
    | V produkcii (Docker) potrebuje trvalý volume alebo S3, inak ich deploy zmaže.
    */
    'disk' => env('RECEIPTS_DISK', 'local'),

    /*
    | Model, ktorý z PDF vytiahne položky a znormalizuje názvy.
    */
    'model' => env('RECEIPTS_MODEL', 'claude-haiku-5-5'),

    'api_key' => env('ANTHROPIC_API_KEY'),

    /*
    | Kategórie položiek — pevný zoznam, oddelený od kategórií transakcií.
    | Kľúče sa ukladajú do receipt_items.category; nemeň ich, len pridávaj.
    */
    'categories' => [
        'pecivo' => 'Pečivo',
        'mliecne' => 'Mliečne a vajcia',
        'maso' => 'Mäso a ryby',
        'ovocie_zelenina' => 'Ovocie a zelenina',
        'trvanlive' => 'Trvanlivé potraviny',
        'mrazene' => 'Mrazené',
        'hotove_jedlo' => 'Hotové jedlo',
        'sladkosti' => 'Sladkosti',
        'slane' => 'Slané pochutiny',
        'nealko' => 'Nealko nápoje',
        'kava_caj' => 'Káva a čaj',
        'alkohol' => 'Alkohol',
        'tabak' => 'Tabak',
        'drogeria' => 'Drogéria',
        'kozmetika' => 'Kozmetika',
        'domacnost' => 'Domácnosť',
        'lieky' => 'Lieky a zdravie',
        'deti' => 'Deti',
        'zvierata' => 'Zvieratá',
        'oblecenie' => 'Oblečenie',
        'elektronika' => 'Elektronika',
        'doprava' => 'Doprava a poplatky',
        'ine' => 'Iné',
    ],

];

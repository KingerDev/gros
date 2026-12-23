<?php

return [

    /*
    | Model asistenta. Odpovedá nad dátami, ktoré si sám vyťahuje cez nástroje,
    | takže potrebuje model, ktorý vie spoľahlivo skladať dotazy.
    */
    'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),

    'api_key' => env('ANTHROPIC_API_KEY'),

    /*
    | Ročná analýza vo Wrapped — beží raz za rok, takže najsilnejší model
    | a vyššie úsilie. Odpoveď je štruktúrovaný JSON.
    */
    'wrapped_model' => env('WRAPPED_MODEL', 'claude-opus-5-6'),
    'wrapped_effort' => env('WRAPPED_EFFORT', 'high'),

    /* Koľkokrát po sebe smie model siahnuť po nástrojoch pri jednej otázke. */
    'max_rounds' => (int) env('ASSISTANT_MAX_ROUNDS', 8),

];

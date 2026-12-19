<?php

return [

    /*
    | Model asistenta. Odpovedá nad dátami, ktoré si sám vyťahuje cez nástroje,
    | takže potrebuje model, ktorý vie spoľahlivo skladať dotazy.
    */
    'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),

    'api_key' => env('ANTHROPIC_API_KEY'),

    /* Koľkokrát po sebe smie model siahnuť po nástrojoch pri jednej otázke. */
    'max_rounds' => (int) env('ASSISTANT_MAX_ROUNDS', 8),

];

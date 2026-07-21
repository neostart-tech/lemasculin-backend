<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Salon historique utilisé par défaut
    |--------------------------------------------------------------------------
    |
    | Le frontend actuellement déployé n'envoie aucune information de salon.
    | Il continue donc à utiliser automatiquement ce salon, sans changement de
    | route, de corps de requête ou de format de réponse.
    |
    */
    'default_slug' => env('DEFAULT_SALON_SLUG', 'le-masculin'),

    /* En-tête facultatif réservé au deuxième frontend. */
    'header' => env('SALON_HEADER', 'X-Salon-Slug'),

    'historical' => [
        'name' => env('DEFAULT_SALON_NAME', 'Le Masculin'),
        'slug' => env('DEFAULT_SALON_SLUG', 'le-masculin'),
        'domain' => env('DEFAULT_SALON_DOMAIN'),
    ],
];

<?php

/*
 * Paiement en ligne. L'agrégateur réel n'est pas choisi : le "driver" actif est remplaçable
 * (ajouter une classe qui implémente App\Payments\PaymentProvider et l'inscrire dans "drivers").
 */
return [
    'driver' => env('PAYMENT_DRIVER', 'fake'),

    'drivers' => [
        'fake' => \App\Payments\FakeProvider::class,
    ],

    // Page de simulation GET /api/dev/payments/{reference} (jamais en production par défaut).
    'fake_pages' => (bool) env('FAKE_PAYMENT_PAGES', env('APP_ENV', 'production') !== 'production'),

    'fake' => [
        // success | failure : résolu tout de suite à la création ; manual : on attend la page de simulation.
        'mode' => env('FAKE_PAYMENT_MODE', 'manual'),
        // Secret HMAC-SHA256 du webhook (en-tête X-Signature = hex(hmac(corps brut))).
        'secret' => env('FAKE_PAYMENT_SECRET', 'fake-payment-secret-change-me'),
        // Adresse publique du backend, utilisée pour fabriquer payment_url (le front n'accepte que https:// ou /paiement/...).
        // Où renvoyer le navigateur après la page de simulation.
        'return_url' => env('FAKE_PAYMENT_RETURN_URL', env('FRONTEND_URL', 'http://localhost:3000')),
        'public_url' => env('FAKE_PAYMENT_URL', env('APP_URL', 'http://localhost')),
    ],
];

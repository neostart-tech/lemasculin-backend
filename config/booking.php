<?php

return [
    // Nombre de rendez-vous pouvant se chevaucher (nombre de fauteuils / coiffeurs en même temps).
    'capacity' => (int) env('BOOKING_CAPACITY', 1),
    // Pas entre deux créneaux proposés, en minutes.
    'step_minutes' => (int) env('BOOKING_STEP_MINUTES', 30),
    // Durée supposée d'un rendez-vous dont la durée n'est pas connue.
    'default_duration' => 30,
    // Combien de jours à l'avance un client peut réserver.
    'max_days_ahead' => (int) env('BOOKING_MAX_DAYS_AHEAD', 180),
];

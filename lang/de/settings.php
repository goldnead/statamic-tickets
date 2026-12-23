<?php

return [
    'sale' => 'Verkauf',
    'legal' => 'Recht und Daten',

    'hold_minutes' => [
        'label' => 'Reservierung in Minuten',
        'description' => 'So lange sind Plätze reserviert, während jemand bezahlt.',
    ],
    'hold_max_hours' => [
        'label' => 'Längste Reservierung in Stunden',
        'description' => 'Manche Zahlungen lassen sich nicht abbrechen, zum Beispiel eine Überweisung. Danach werden die Plätze trotzdem frei. Kommt das Geld noch später und ist alles voll, muss es erstattet werden.',
    ],
    'max_per_order' => [
        'label' => 'Karten je Bestellung',
        'description' => 'Gilt, wenn beim Verkauf nichts anderes steht.',
    ],
    'terms_url' => [
        'label' => 'Link zu den AGB',
        'description' => 'Steht über dem Bestellknopf. Leer lassen, wenn es keine gibt.',
    ],
    'privacy_url' => [
        'label' => 'Link zum Datenschutz',
        'description' => 'Steht über dem Bestellknopf.',
    ],
    'retention_days' => [
        'label' => 'Namen löschen nach Tagen',
        'description' => 'So viele Tage nach dem Termin verschwinden Namen und E-Mail-Adressen aus den Bestellungen. Die Zahlen bleiben. 0 heißt: nie.',
    ],
];

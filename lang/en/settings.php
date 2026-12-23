<?php

return [
    'sale' => 'Sale',
    'legal' => 'Legal and data',

    'hold_minutes' => [
        'label' => 'Reservation in minutes',
        'description' => 'How long seats stay reserved while somebody pays.',
    ],
    'hold_max_hours' => [
        'label' => 'Longest reservation in hours',
        'description' => 'Some payments cannot be stopped, a bank transfer for example. After this time the seats go back on sale anyway. If the money arrives even later and everything is full, it has to be refunded.',
    ],
    'max_per_order' => [
        'label' => 'Tickets per order',
        'description' => 'Applies unless the sale says otherwise.',
    ],
    'terms_url' => [
        'label' => 'Link to the terms',
        'description' => 'Shown above the order button. Leave empty if there are none.',
    ],
    'privacy_url' => [
        'label' => 'Link to the privacy policy',
        'description' => 'Shown above the order button.',
    ],
    'retention_days' => [
        'label' => 'Erase names after days',
        'description' => 'This many days after the date, names and e-mail addresses are removed from the orders. The numbers stay. 0 means never.',
    ],
];

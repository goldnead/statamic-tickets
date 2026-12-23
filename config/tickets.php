<?php

return [

    /*
    | Where the public pages live: /tickets/sale/…, /tickets/order/…, /tickets/door/…
    | Read once when the routes are registered. Orders already sent by e-mail
    | link to these addresses, so change it before the first sale or not at all.
    */
    'route_prefix' => env('TICKETS_ROUTE_PREFIX', 'tickets'),

    /*
    | The layout around the order pages. Null uses the plain one that ships with
    | the addon. A name such as `layout` uses your site's own Antlers or Blade
    | layout; the page arrives there as `template_content`.
    */
    'layout' => null,

    /*
    | How long seats stay reserved while somebody pays. After that the payment
    | provider is asked to close the payment. Only when nobody can pay it any
    | more do the seats go back on sale.
    */
    'hold_minutes' => 15,

    /*
    | Some payments cannot be closed (a bank transfer, for example). Their seats
    | go back on sale after this many hours, whatever the provider says. Money
    | that arrives even later gets a seat if one is left. If not, the order is
    | shown as overbooked and has to be refunded.
    */
    'hold_max_hours' => 24,

    /* The most tickets one order can hold, unless the sale says otherwise. */
    'max_per_order' => 10,

    /*
    | Names and e-mail addresses are removed from orders this many days after
    | the date took place. The numbers stay. 0 keeps them for good.
    */
    'retention_days' => 90,

    /* Linked above the order button when set. */
    'terms_url' => null,
    'privacy_url' => null,

    'cp' => [
        'per_page' => 50,
    ],

];

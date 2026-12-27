<?php

return [
    'hello' => 'Hello :name,',
    'hello_nobody' => 'Hello,',
    'to_order' => 'View the order',
    'questions' => 'Questions about the event? Just reply to this e-mail.',

    'tickets' => [
        'subject' => 'Tickets for :event',
        'body' => 'here is the ticket for :event. At the door the code is enough, on a phone or on paper.|here are the :count tickets for :event. At the door one code per person is enough, on a phone or on paper.',
        'alt' => 'Entry code, :type',
        'no_images' => 'No code to be seen? It is also on the page of the order.',
        'keep' => 'Every code works once. Whoever has it gets in with it, so please do not share it in public.',
    ],
    'moved' => [
        'subject' => 'New date: :event',
        'body' => ':event has been moved. The new date is :when. It was :previous. :valid If the new date does not work, please reply to this e-mail.',
        'valid' => 'The tickets stay valid.',
        'some_valid' => 'Tickets with a refund under way are not valid. All others stay valid.',
    ],
    'called_off' => [
        'subject' => 'Cancelled: :event',
        'body' => ':event on :when will not take place. :refund',
        'refund' => ':seller takes care of the refund. There will be another e-mail once the money is on its way.',
    ],
    'refunded' => [
        'subject' => 'Refund for :event',
        'body' => 'one ticket for :event has been cancelled and will be refunded. The money goes back the way it was paid. This usually takes a few working days.|:count tickets for :event have been cancelled and will be refunded. The money goes back the way it was paid. This usually takes a few working days.',
    ],
    'cancelled' => [
        'subject' => 'Cancelled: :event',
        'body' => 'one ticket for :event has been cancelled and is no longer valid.|:count tickets for :event have been cancelled and are no longer valid.',
    ],
    'chargeback' => [
        'subject' => 'Tickets for :event are no longer valid',
        'body' => 'the bank has taken back the payment for order :number. The tickets for :event are therefore no longer valid. If this was a mistake, please reply to this e-mail.',
    ],
    'overbooked' => [
        'subject' => 'No seats left: :event',
        'body' => 'the payment for :event arrived when no seats were left. Unfortunately there are no tickets. The amount of :total is refunded by :seller.',
    ],
    // Instead of "overbooked" when the date has been called off.
    'paid_late' => [
        'subject' => 'Cancelled: :event',
        'body' => 'the payment for :event on :when has arrived, but the event will not take place. There are no tickets for it. The amount of :total is refunded by :seller.',
    ],
    'paid_late_seller' => [
        'subject' => 'Please refund: order :number for :event',
        'body' => ':event on :when has been cancelled, and a payment for it has arrived all the same. Order :number by :name did not get any tickets. Please refund :total.',
    ],
    'refund_failed_seller' => [
        'subject' => 'Refund failed: order :number for :event',
        'body' => 'a refund of order :number by :name did not go through. It was for: :tickets. No money has moved for that. :good_again Please refund it once more in the Control Panel, as soon as no other refund of this order is under way: on the order, or on the payments screen for a ticket that has been used. The payment provider knows why it failed.',
        'good_again' => 'What has not been used yet is good for :event on :when again.',
    ],
    'refund_came_back_seller' => [
        'subject' => 'Refund came back: order :number for :event',
        'body' => 'a refund of order :number by :name for :event on :when did not arrive, and the money is back. :cancelled Please sort out how :name gets the money, by bank transfer for example, or with a new refund on the payments screen. If a new refund is under way already, there is nothing to do.',
        'cancelled' => 'It was for: :tickets. That stays cancelled.',
    ],
    'overbooked_seller' => [
        'subject' => 'Please refund: order :number for :event',
        'body' => 'a payment arrived when no seats were left for :event on :when. Order :number by :name did not get any tickets. Please refund :total, or raise the number of seats and arrange a new order.',
    ],
];

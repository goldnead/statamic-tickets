<?php

use Goldnead\Tickets\Door;
use Goldnead\Tickets\Integrations\PersonalData;
use Statamic\Facades\User;

it('hands over what it knows about a person, and forgets them', function () {
    $sale = $this->sale();
    $this->order($sale, [1], 'other', 'someone@example.test');
    $order = $this->paidOrder($sale, [2]);
    $user = User::make()->email('Gast@Example.test');
    $data = app(PersonalData::class);

    expect($data->available())->toBeTrue()
        ->and($data->collect($user)['orders'])->toHaveCount(1)
        ->and($data->collect($user)['orders'][0])->toMatchArray(['number' => $order->number(), 'email' => 'gast@example.test', 'status' => 'paid'])
        ->and($data->collect($user)['orders'][0]['tickets'])->toHaveCount(2);

    $data->erase($user);

    expect($order->fresh()->only('name', 'email', 'buyer_key'))->toBe(['name' => null, 'email' => null, 'buyer_key' => null])
        ->and($data->collect($user)['orders'])->toBe([])
        // Paid is paid.
        ->and(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('ok');
});

<?php

use Goldnead\Tickets\Door;
use Goldnead\Tickets\Refunds;

beforeEach(function () {
    $this->concert = $this->sale();
    $this->guest = $this->paidOrder($this->concert, [2]);
    $this->code = $this->guest->tickets[0]->code;
});

it('lets a ticket in once', function () {
    $this->get($this->concert->doorUrl())->assertOk()->assertSee('0 / 2')->assertHeader('Cache-Control', 'no-store, private');

    $scan = fn () => $this->postJson($this->concert->doorUrl('tickets.door.scan'), ['code' => $this->code])->assertOk();

    $scan()->assertJson(['result' => 'ok', 'name' => 'Gerda Gast', 'type' => 'Normalpreis', 'count' => ['in' => 1, 'all' => 2]]);
    $scan()->assertJson(['result' => 'used', 'count' => ['in' => 1, 'all' => 2]]);
});

it('does not let in what is no ticket for this evening', function () {
    $other = $this->sale();
    $foreign = $this->paidOrder($other, [1], 'browser-2')->tickets[0]->code;
    $url = $this->concert->doorUrl('tickets.door.scan');

    $this->postJson($url, ['code' => str_repeat('a', 32)])->assertJson(['result' => 'unknown']);
    $this->postJson($url, ['code' => 'WIFI:S:Kirche;;'])->assertJson(['result' => 'unknown']);
    $this->postJson($url, ['code' => $foreign])->assertJson(['result' => 'other_date']);
    $this->postJson($this->concert->doorUrl('tickets.door.admit'), ['ticket' => $other->tickets()->value('id')])->assertNotFound();

    expect($other->tickets()->whereNotNull('checked_in_at')->count())->toBe(0);
});

it('does not know a reservation nobody has paid for', function () {
    $this->order($this->concert, [1], 'browser-2');

    $this->postJson($this->concert->doorUrl('tickets.door.scan'), ['code' => $this->lastOrder()->tickets[0]->code])
        ->assertJson(['result' => 'cancelled']);
});

it('finds a guest by name, address or number and takes a wrong tap back', function () {
    $search = fn (string $term) => $this->postJson($this->concert->doorUrl('tickets.door.search'), ['term' => $term])->assertOk()->json('tickets');

    expect($search('gerda'))->toHaveCount(2)
        ->and($search('GAST@example'))->toHaveCount(2)
        ->and($search($this->guest->number()))->toHaveCount(2)
        ->and($search('g'))->toBe([])
        ->and($search('%%'))->toBe([])
        ->and($search('__'))->toBe([])
        ->and($search('Niemand'))->toBe([]);

    $id = $search('gerda')[0]['id'];
    $this->postJson($this->concert->doorUrl('tickets.door.admit'), ['ticket' => $id])->assertJson(['result' => 'ok']);
    $this->postJson($this->concert->doorUrl('tickets.door.undo'), ['ticket' => $id, 'since' => $search('gerda')[0]['since']])
        ->assertJson(['result' => 'undone', 'count' => ['in' => 0]]);
    $this->postJson($this->concert->doorUrl('tickets.door.admit'), ['ticket' => $id])->assertJson(['result' => 'ok']);
});

it('takes back only the check-in that was on the screen', function () {
    $post = fn (string $what, array $data) => $this->postJson($this->concert->doorUrl('tickets.door.'.$what), $data)->assertOk();
    $id = $this->guest->tickets[0]->id;
    $post('admit', ['ticket' => $id]);
    // Two phones show the same wrong tap.
    $since = $post('search', ['term' => 'gerda'])->json('tickets.0.since');
    $post('undo', ['ticket' => $id, 'since' => $since])->assertJson(['result' => 'undone']);
    // The second one is late, and nobody has come in yet.
    $post('undo', ['ticket' => $id, 'since' => $since])->assertJson(['result' => 'undone']);

    $this->travel(5)->minutes();
    $post('scan', ['code' => $this->code])->assertJson(['result' => 'ok']);
    $loaded = $this->guest->tickets[0]->fresh();
    $post('undo', ['ticket' => $id, 'since' => $since])->assertJson(['result' => 'used', 'name' => 'Gerda Gast', 'count' => ['in' => 1]]);
    $post('undo', ['ticket' => $id])->assertJson(['result' => 'used']);
    $post('scan', ['code' => $this->code])->assertJson(['result' => 'used']);

    // The other phone is quicker by a blink.
    app(Door::class)->undo($loaded);
    $this->travel(5)->minutes();
    $post('scan', ['code' => $this->code])->assertJson(['result' => 'ok']);
    app(Door::class)->undo($loaded);
    $post('scan', ['code' => $this->code])->assertJson(['result' => 'used']);
});

it('lets nobody in once the date has been called off, and still takes a check-in back', function () {
    $post = fn (string $what, array $data) => $this->postJson($this->concert->doorUrl('tickets.door.'.$what), $data)->assertOk();
    [$inside, $outside] = $this->guest->tickets->all();
    $post('scan', ['code' => $inside->code])->assertJson(['result' => 'ok']);

    $this->concert->occurrence->cancel();

    $post('scan', ['code' => $outside->code])->assertJson(['result' => 'cancelled', 'count' => ['in' => 1]]);
    $post('admit', ['ticket' => $outside->id])->assertJson(['result' => 'cancelled', 'count' => ['in' => 1]]);
    $this->get($this->concert->doorUrl())->assertOk()->assertSee(__('tickets::public.cancelled'));

    // The button of the one inside still works, or nobody could refund that ticket with the others.
    $found = collect($post('search', ['term' => 'gerda'])->json('tickets'))->keyBy('id');
    expect($found[$inside->id]['admits'])->toBeTrue()->and($found[$outside->id]['admits'])->toBeFalse();
    $post('undo', ['ticket' => $inside->id, 'since' => $found[$inside->id]['since']])->assertJson(['result' => 'undone']);

    app(Refunds::class)->cancel($this->guest->fresh());
    expect($this->guest->validTickets()->count())->toBe(0);
});

it('opens to the current link only', function () {
    $old = $this->concert->doorUrl();
    $this->get(preg_replace('/signature=.{4}/', 'signature=0000', $old))->assertForbidden();
    $this->get(route('tickets.door', ['ticketSale' => $this->concert->uuid, 'version' => 1]))->assertForbidden();

    $this->concert->increment('door_version');
    $this->get($old)->assertForbidden();
    $this->get($this->concert->fresh()->doorUrl())->assertOk();

    // The day after is still fine, a week later is not.
    $this->travelTo($this->concert->occurrence->starts_at->addHours(20));
    $this->get($this->concert->fresh()->doorUrl())->assertOk();
    $this->travel(7)->days();
    $this->get($this->concert->fresh()->doorUrl())->assertForbidden();
});

it('reads a code out of an address', function () {
    expect(app(Door::class)->scan($this->concert, 'https://choir.test/x/'.strtoupper($this->code).'?a=1')['result'])->toBe('ok');
});

it('serves the script the page asks for', function () {
    preg_match('/<script src="([^"]+)"/', $this->get($this->concert->doorUrl())->getContent(), $match);

    $this->get(html_entity_decode($match[1]))->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
});

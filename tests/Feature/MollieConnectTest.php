<?php

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Exceptions\MollieRefused;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
use Goldnead\Tickets\Refunds;
use Goldnead\Tickets\Sales;
use Goldnead\Tickets\Support\ConnectedMollie;
use Goldnead\Tickets\Support\Quote;
use Goldnead\Tickets\Tests\Fakes\FakeMollie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->mollie = FakeMollie::install()->account('Klangfarben')->account('Nebenan');

    /** A seller whose own account is connected. */
    $this->choir = function (string $name = 'Klangfarben'): Seller {
        $seller = $this->seller(['name' => 'Chor '.$name, 'payout' => null]);
        app(MollieConnect::class)->connect($seller, 'code-'.$name);

        return $seller;
    };

    /** What Mollie does when something happens to a payment. */
    $this->mollieCalls = function (Seller $seller, string $id) {
        return $this->post(route('tickets.mollie.webhook', ['ticketSeller' => $seller->uuid]), ['id' => $id]);
    };

    $this->mollieSays = function (string $status, ?string $id = null) {
        $id ??= $this->mollie->lastId();
        $this->mollie->payments[$id]['status'] = $status;

        return $this->post($this->mollie->payments[$id]['payload']['webhookUrl'], ['id' => $id]);
    };
});

it('connects an account from the Control Panel', function () {
    $this->signIn();
    $seller = $this->seller(['payout' => null]);

    $there = $this->post(cp_route('tickets.sellers.connect', ['ticketSeller' => $seller->id]))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($there, PHP_URL_QUERY), $query);

    expect($there)->toStartWith('https://my.mollie.com/oauth2/authorize?')
        ->and($query['client_id'])->toBe('app_site')->and($query['redirect_uri'])->toBe(route('tickets.mollie.callback'));

    $this->get(route('tickets.mollie.callback', ['code' => 'code-Klangfarben', 'state' => $query['state']]))
        ->assertRedirect(cp_route('tickets.sellers.index'))->assertSessionHas('success', __('tickets::cp.mollie.ready'));

    $seller->refresh();
    expect($seller->accountState())->toBe('ready')->and($seller->gateway())->toBeInstanceOf(ConnectedMollie::class)
        // The keys are readable neither in the database nor where a seller is printed.
        ->and(DB::table('ticket_sellers')->value('mollie'))->not->toContain('refresh-')
        ->and($seller->toJson())->not->toContain('refresh-');

    $this->get(cp_route('tickets.sellers.index'))->assertOk()->assertSee('Mollie: Klangfarben')->assertDontSee('refresh-');
});

it('connects nothing when the answer is not from the one who asked', function () {
    $seller = $this->seller(['payout' => null]);
    $url = app(MollieConnect::class)->url($seller, '/back');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $callback = fn (array $with) => $this->get(route('tickets.mollie.callback', $with));

    $callback(['code' => 'code-Nebenan', 'state' => 'somebody-else'])->assertForbidden();
    // Used up by the first answer, right or wrong.
    $callback(['code' => 'code-Klangfarben', 'state' => $query['state']])->assertForbidden();
    expect($seller->fresh()->accountState())->toBe('none');
});

it('says so when the seller changes their mind or Mollie says no', function (array $answer) {
    $seller = $this->seller(['payout' => null]);
    parse_str((string) parse_url(app(MollieConnect::class)->url($seller, '/back'), PHP_URL_QUERY), $query);

    $this->get(route('tickets.mollie.callback', $answer + ['state' => $query['state']]))
        ->assertRedirect('/back')->assertSessionHas('error', __('tickets::cp.mollie.not_connected'));
    expect($seller->fresh()->accountState())->toBe('none');
})->with([
    'cancelled' => [['error' => 'access_denied']],
    'a used code' => [['code' => 'code-Unknown']],
]);

it('hides the button on a site that is not registered with Mollie', function () {
    config()->set('tickets.mollie.client_id', null);
    $this->signIn();
    $seller = $this->seller(['payout' => null]);

    $this->get(cp_route('tickets.sellers.index'))->assertOk()->assertDontSee('\/mollie"', false);
    $this->post(cp_route('tickets.sellers.connect', ['ticketSeller' => $seller->id]))->assertNotFound();
});

it('sends the money to the seller and nobody else', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);

    $url = $this->order($sale, [2]);
    $payment = $this->mollie->payments[$this->mollie->lastId()];

    expect($url)->toBe('https://pay.test/'.$this->mollie->lastId())
        ->and($payment['account'])->toBe('Klangfarben')
        ->and($payment['payload']['profileId'])->toBe('pfl_Klangfarben')
        ->and($payment['payload']['amount'])->toBe(['currency' => 'EUR', 'value' => '30.00'])
        ->and($payment['payload'])->not->toHaveKey('applicationFee')
        ->and($payment['payload']['testmode'] ?? false)->toBeFalse()
        // The account of the site knows nothing about it.
        ->and($this->provider->payments)->toBe([])
        ->and($this->lastOrder()->payment()->meta['sold_by'])->toBe('Chor Klangfarben');

    ($this->mollieSays)('paid')->assertOk();

    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid)->and($sale->fresh()->taken)->toBe(2);
});

it('makes test payments when the site is in test mode, even before Mollie is done checking', function () {
    config()->set('tickets.mollie.test', true);
    $this->mollie->account('Neu', verified: false, receives: false);

    $this->order($this->sale(['seller_id' => ($this->choir)('Neu')->id]), [1]);

    expect($this->mollie->payments[$this->mollie->lastId()]['payload']['testmode'])->toBeTrue();

    // And asks about them in the same mode, or Mollie would not know them.
    ($this->mollieSays)('paid')->assertOk();
    app(Refunds::class)->cancel($this->lastOrder());

    expect($this->lastOrder()->validTickets()->count())->toBe(0)->and($this->mollie->refunds)->toHaveCount(1);
});

it('gives the seats back when the payment runs out', function () {
    $sale = $this->sale(['seller_id' => ($this->choir)()->id]);
    $this->order($sale, [2]);
    ($this->mollieSays)('expired')->assertOk();

    expect($this->lastOrder()->status)->toBe(OrderStatus::Released)->and($sale->fresh()->taken)->toBe(0);
});

it('closes the payment at Mollie when the reservation is over', function () {
    $sale = $this->sale(['seller_id' => ($this->choir)()->id]);
    $this->order($sale, [2]);

    $this->travel(20)->minutes();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($this->mollie->payments[$this->mollie->lastId()]['status'])->toBe('canceled')->and($sale->fresh()->taken)->toBe(0);
});

it('takes a refund from the account the money went to', function () {
    $mine = $this->sale(['seller_id' => ($this->choir)()->id]);
    $other = $this->sale(['seller_id' => ($this->choir)('Nebenan')->id]);

    foreach ([$mine, $other] as $i => $sale) {
        $this->order($sale, [1], 'browser-'.$i);
        ($this->mollieSays)('paid')->assertOk();
    }

    app(Refunds::class)->cancel($this->lastOrder());

    expect($this->mollie->refunds)->toBe([['account' => 'Nebenan', 'payment' => $this->mollie->lastId(), 'value' => '15.00']])
        ->and($this->lastOrder()->validTickets()->count())->toBe(0)->and($this->lastOrder()->payment()->refunded_cent)->toBe(1500)
        ->and($other->fresh()->taken)->toBe(0)->and($mine->fresh()->taken)->toBe(1)
        ->and($this->provider->refunds)->toBe([]);
});

it('does not let one seller pay the orders of another', function () {
    $mine = ($this->choir)();
    $other = ($this->choir)('Nebenan');
    $this->order($this->sale(['seller_id' => $mine->id]), [1]);
    $order = $this->lastOrder();
    $id = $this->mollie->lastId();

    // Asks the other seller's account about this payment.
    ($this->mollieCalls)($other, $id);
    expect($order->fresh()->status)->toBe(OrderStatus::Held);

    // A real, paid payment in the other account that claims to be for this order.
    $this->mollie->payments['tr_forged'] = ['account' => 'Nebenan', 'status' => 'paid', 'payload' => [
        'amount' => ['currency' => 'EUR', 'value' => '15.00'], 'metadata' => $this->mollie->payments[$id]['payload']['metadata'],
    ]];
    ($this->mollieCalls)($other, 'tr_forged');

    expect($order->fresh()->status)->toBe(OrderStatus::Held)->and($order->payment()->provider_id)->toBe($id);

    // From the right account the same note is believed: the site went down
    // before it could store the id.
    Payment::query()->whereKey($order->payment_id)->update(['provider_id' => 'never-stored']);
    ($this->mollieSays)('paid', $id)->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('asks for a new key when the old one is over, once', function () {
    $sale = $this->sale(['seller_id' => ($this->choir)()->id]);
    $this->order($sale, [1], 'browser-1');
    expect($this->mollie->keysGiven)->toBe(1);

    $this->travel(2)->hours();
    $this->order($sale, [1], 'browser-2');
    $this->order($sale, [1], 'browser-3');
    expect($this->mollie->keysGiven)->toBe(2);
});

it('gets a new key when Mollie does not accept the one it has', function () {
    $this->order($this->sale(['seller_id' => ($this->choir)()->id]), [1]);
    $this->mollie->forgetKeys();

    // Mollie calls again on anything but a 200.
    ($this->mollieSays)('paid')->assertServiceUnavailable();
    ($this->mollieSays)('paid')->assertOk();

    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid);
});

it('stops selling when the seller has withdrawn the access', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->mollie->accounts['Klangfarben']['revoked'] = true;
    $this->travel(2)->hours();

    $this->artisan('tickets:accounts')->assertSuccessful();

    expect($seller->fresh()->accountState())->toBe('lost')->and($seller->fresh()->gateway())->toBeNull();
    expect(fn () => $this->order($sale, [1]))->toThrow(OrderRefused::class);
    expect($sale->fresh()->taken)->toBe(0)->and($this->provider->payments)->toBe([]);

    // Connecting the same account again brings everything back.
    $this->mollie->accounts['Klangfarben']['revoked'] = false;
    app(MollieConnect::class)->connect($seller->fresh(), 'code-Klangfarben');
    $this->order($sale, [1]);
    expect($sale->fresh()->taken)->toBe(1);
});

it('does not take a seller off sale because Mollie is down', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->mollie->keysFailWith = 500;
    $this->travel(2)->hours();

    $this->artisan('tickets:accounts')->assertSuccessful();
    expect(fn () => $this->order($sale, [1]))->toThrow(RuntimeException::class);
    expect($seller->fresh()->accountState())->toBe('ready')->and($sale->fresh()->taken)->toBe(0);

    $this->mollie->keysFailWith = null;
    $this->order($sale, [1]);
    expect($sale->fresh()->taken)->toBe(1);
});

it('waits until Mollie has checked the seller, and then starts by itself', function () {
    $this->mollie->account('Neu', receives: false);
    $seller = ($this->choir)('Neu');
    expect($seller->accountState())->toBe('waiting')->and($seller->gateway())->toBeNull();

    $this->mollie->accounts['Neu']['receives'] = true;
    $this->artisan('tickets:accounts')->assertSuccessful();

    expect($seller->fresh()->accountState())->toBe('ready');
});

it('keeps the account while it may be needed for a refund', function () {
    $this->signIn();
    $seller = ($this->choir)();
    $this->order($this->sale(['seller_id' => $seller->id]), [1]);
    ($this->mollieSays)('paid');
    $disconnect = fn () => $this->delete(cp_route('tickets.sellers.disconnect', ['ticketSeller' => $seller->id]))->assertRedirect();

    $disconnect()->assertSessionHas('error', __('tickets::cp.mollie.in_use'));
    expect(fn () => app(MollieConnect::class)->connect($seller->fresh(), 'code-Nebenan'))
        ->toThrow(__('tickets::cp.mollie.other_account', ['name' => 'Klangfarben']));
    expect($seller->fresh()->mollie['name'])->toBe('Klangfarben')->and($this->mollie->revoked)->toBe([]);

    $this->travel(2)->months();
    $disconnect()->assertSessionHas('success');
    expect($seller->fresh()->mollie)->toBeNull()->and($this->mollie->revoked)->toBe(['refresh-Klangfarben']);
});

it('keeps the account as long as money is on its way, however long ago the date was', function (Closure $trouble) {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->order($sale, [2]);
    $trouble->call($this, $sale);
    $this->travel(20)->days();

    expect(fn () => app(MollieConnect::class)->disconnect($seller->fresh()))->toThrow(__('tickets::cp.mollie.in_use'));
    expect(fn () => app(MollieConnect::class)->connect($seller->fresh(), 'code-Nebenan'))->toThrow(MollieRefused::class);
    expect($this->mollie->revoked)->toBe([]);
})->with([
    'called off and not refunded' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $sale->occurrence->cancel();
    }],
    'paid twice' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->flag('paid_twice');
    }],
    'a refund that is not through' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->tickets()->update(['refund_requested_at' => now()]);
    }],
    // The tickets do not say so, because the guests were there.
    'a refund of used tickets that is not through' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->tickets()->update(['checked_in_at' => now()]);
        DB::table('payment_refund_requests')->insert([
            'payment_id' => $this->lastOrder()->payment_id, 'token' => '00000000-0000-4000-8000-000000000001', 'reference' => 're_1',
            'amount_cent' => 1500, 'lines' => '[]', 'created_at' => now(),
        ]);
    }],
    'a refund that is not through, of a payment that has turned a year old since' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->payment()->forceFill(['created_at' => now()->subDays(360)])->save();
        DB::table('payment_refund_requests')->insert([
            'payment_id' => $this->lastOrder()->payment_id, 'token' => '00000000-0000-4000-8000-000000000002', 'reference' => 're_2',
            'amount_cent' => 1500, 'lines' => '[]', 'created_at' => now(),
        ]);
    }],
    'a date that is not over yet' => [function (Sale $sale) {
        ($this->mollieSays)('paid');
        $sale->occurrence->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(20)]);
    }],
    'a bank transfer after the seats were let go' => [function (Sale $sale) {
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        app(BoxOffice::class)->release($this->lastOrder());
    }],
    'paid, and something went wrong before the tickets went out' => [function (Sale $sale) {
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now()]);
    }],
    'paid, and the tickets are going out right now' => [function (Sale $sale) {
        $sale->occurrence->update(['starts_at' => now()->addDay()]);
        $this->lastOrder()->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
    }],
]);

it('lets go of the account after a year, when Mollie refunds nothing any more', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->order($sale, [2]);
    ($this->mollieSays)('paid');
    // Everybody got their money at the door, and nobody noted it here.
    $sale->occurrence->cancel();
    $this->travel(367)->days();

    app(MollieConnect::class)->disconnect($seller->fresh());

    expect($seller->fresh()->accountState())->toBe('none');
});

it('takes no payment for an account that was disconnected a moment ago', function () {
    $seller = ($this->choir)();
    // As the request of a buyer has read it, with a key that still works.
    $gateway = $seller->fresh()->gateway();
    app(MollieConnect::class)->disconnect($seller);

    expect(fn () => $gateway->createPayment(['amount' => ['currency' => 'EUR', 'value' => '15.00']]))->toThrow(ProviderUnavailable::class);
    expect($this->mollie->payments)->toBe([]);
});

it('sells for nobody when the sale gets another seller before the seats are taken', function () {
    $sale = $this->sale(['seller_id' => ($this->choir)()->id]);
    $quote = Quote::for($sale->load('seller', 'types'), [$sale->types[0]->uuid => 1]);
    Sale::query()->whereKey($sale->id)->update(['seller_id' => ($this->choir)('Nebenan')->id]);

    // Neither to the one the buyer has not seen, nor to the one who does not sell any more.
    expect(fn () => app(BoxOffice::class)->order($quote, 'Gerda Gast', 'gast@example.test', 'browser-1'))
        ->toThrow(OrderRefused::class, __('tickets::public.refused.changed'))
        ->and($this->mollie->payments)->toBe([])
        ->and($sale->fresh()->taken)->toBe(0)->and($sale->orders()->count())->toBe(0);
});

it('keeps the seller of a sale once somebody has ordered', function () {
    $mine = ($this->choir)();
    $other = ($this->choir)('Nebenan');
    $sale = $this->sale(['seller_id' => $mine->id]);
    $save = fn (Seller $seller) => app(Sales::class)->save($sale->fresh(), ['seller_id' => $seller->id, 'capacity' => 100],
        $sale->types->map(fn ($type) => $type->only('uuid', 'name', 'price_cent'))->all());

    $save($other);
    $save($mine);
    $this->order($sale, [1]);

    expect(fn () => $save($other))->toThrow(__('tickets::cp.refused.seller_fixed'));
    expect($save($mine)->seller_id)->toBe($mine->id);
});

it('goes by the payment and not by the sale when it looks whose money it is', function () {
    $this->signIn();
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->order($sale, [1]);
    ($this->mollieSays)('paid');
    // The buyer's request had read the sale before somebody changed it.
    $sale->update(['seller_id' => $this->seller()->id]);

    $this->delete(cp_route('tickets.sellers.destroy', ['ticketSeller' => $seller->id]))
        ->assertRedirect()->assertSessionHas('error', __('tickets::cp.mollie.in_use'));

    expect($seller->fresh()->accountState())->toBe('ready')->and($this->mollie->revoked)->toBe([]);
});

it('tells Mollie the right address on a site in a folder', function (?string $configured, string $expected) {
    config()->set('statamic-payments.webhook_url', $configured);
    $sale = $this->sale(['seller_id' => ($this->choir)()->id]);
    app('url')->setRequest(Request::create('https://choir.test/shop/index.php/x', server: [
        'SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/var/www/shop/index.php', 'PHP_SELF' => '/shop/index.php/x',
    ]));

    $this->order($sale, [1]);

    expect($this->mollie->payments[$this->mollie->lastId()]['payload']['webhookUrl'])
        ->toBe($expected.'/tickets/mollie/webhook/'.$sale->seller->uuid);
})->with([
    'its own' => [null, 'https://choir.test/shop/index.php'],
    'a tunnel' => ['https://tunnel.test/deep/!/statamic-payments/webhook', 'https://tunnel.test/deep'],
    'something else' => ['https://tunnel.test/in', 'https://tunnel.test'],
]);

it('lets Mollie call again when the trouble is on this side', function () {
    $seller = ($this->choir)();
    $this->order($this->sale(['seller_id' => $seller->id]), [1]);
    // Stored with an APP_KEY that is gone.
    DB::table('ticket_sellers')->where('id', $seller->id)->update(['mollie' => 'not-readable']);

    ($this->mollieSays)('paid')->assertServiceUnavailable();
});

it('does not bring half an account back when it is disconnected during a check', function () {
    $seller = ($this->choir)();
    $checked = $seller->fresh();
    app(MollieConnect::class)->disconnect($seller);

    app(MollieConnect::class)->check($checked);

    expect($seller->fresh()->accountState())->toBe('none');
});

it('writes nothing about the old account down for the new one', function () {
    $seller = ($this->choir)();
    $checked = $seller->fresh();
    app(MollieConnect::class)->disconnect($seller);
    app(MollieConnect::class)->connect($seller, 'code-Nebenan');
    $account = $seller->fresh()->mollie;

    // Mollie was asked about the first one, and its answer comes now.
    app(MollieConnect::class)->check($checked);

    expect($seller->fresh()->mollie)->toBe($account);
});

it('notices at the first refused sale that the access is gone', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $this->mollie->accounts['Klangfarben']['revoked'] = true;
    $this->mollie->forgetKeys();

    foreach (['ready', 'lost'] as $i => $state) {
        expect(fn () => $this->order($sale, [1], 'browser-'.$i))->toThrow(Exception::class);
        expect($seller->fresh()->accountState())->toBe($state);
    }

    expect($sale->fresh()->taken)->toBe(0);
});

it('lets only those who manage sales connect an account', function () {
    $seller = $this->seller(['payout' => null]);
    $this->signIn(['view tickets']);

    $this->postJson(cp_route('tickets.sellers.connect', ['ticketSeller' => $seller->id]))->assertForbidden();
    $this->deleteJson(cp_route('tickets.sellers.disconnect', ['ticketSeller' => $seller->id]))->assertForbidden();
});

it('never uses the account of the site for a seller who has none', function () {
    $seller = ($this->choir)();
    $sale = $this->sale(['seller_id' => $seller->id]);
    $seller->update(['mollie' => null]);

    expect(fn () => $this->order($sale, [1]))->toThrow(OrderRefused::class);
    expect($this->provider->payments)->toBe([])->and(Order::query()->where('status', OrderStatus::Held->value)->count())->toBe(0);
});

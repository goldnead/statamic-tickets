<?php

namespace Goldnead\Tickets\Http\Controllers;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Support\Page;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** Where the buyer lands after paying, and where the link in the e-mail leads. */
class OrderController extends Controller
{
    public function show(string $ticketOrder): Response
    {
        $order = Order::query()->with('sale.occurrence', 'sale.seller', 'tickets.type')->where('uuid', $ticketOrder)->firstOrFail();

        return Page::show('order', __('tickets::public.your_order'), [
            'order' => $order,
            'sale' => $order->sale,
            'seller' => $order->sale->seller,
            'payUrl' => $order->payment()?->meta['checkout_url'] ?? null,
        ]);
    }
}

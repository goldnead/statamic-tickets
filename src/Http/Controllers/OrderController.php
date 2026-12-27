<?php

namespace Goldnead\Tickets\Http\Controllers;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use Goldnead\Tickets\Support\Page;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** Where the buyer lands after paying, and where the link in the e-mail leads. */
class OrderController extends Controller
{
    public function show(string $ticketOrder, Refunds $refunds): Response
    {
        // No code on the page that is refused at the door.
        $refunds->closeDoor(Order::query()->where('uuid', $ticketOrder)->value('payment_id'));

        $order = Order::query()->with('sale.occurrence', 'sale.seller', 'tickets.type')->where('uuid', $ticketOrder)->firstOrFail();

        return Page::show('order', __('tickets::public.your_order'), [
            'order' => $order,
            'sale' => $order->sale,
            'seller' => $order->sale->seller,
            // Here and not in the view, because a site can have its own copy of that.
            'payUrl' => $order->sale->occurrence->isCancelled() ? null : $order->payment()?->meta['checkout_url'] ?? null,
        ]);
    }
}

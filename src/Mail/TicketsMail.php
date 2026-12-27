<?php

namespace Goldnead\Tickets\Mail;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** The tickets themselves, with a code for each. Works without a network at the door. */
class TicketsMail extends Mailable
{
    /** @param Collection<int, Ticket> $tickets */
    public function __construct(public Order $order, public Collection $tickets) {}

    public function envelope(): Envelope
    {
        $seller = $this->order->sale->seller;

        return new Envelope(
            // Sent by the site, answered by the choir.
            replyTo: [new Address($seller->email, $seller->name)],
            subject: __('tickets::mail.tickets.subject', ['event' => $this->order->sale->title()]),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'tickets::mail.tickets', with: [
            'order' => $this->order,
            'sale' => $this->order->sale,
            'seller' => $this->order->sale->seller,
            'name' => $this->order->name,
            'tickets' => $this->tickets,
        ]);
    }
}

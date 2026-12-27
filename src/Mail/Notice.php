<?php

namespace Goldnead\Tickets\Mail;

use Carbon\CarbonImmutable;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Models\Order;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * Every other message about an order: moved, called off, refunded, overbooked.
 *
 * One class, because they differ in nothing but words. The words are in
 * `lang/…/mail.php` under the kind.
 */
class Notice extends Mailable
{
    /** @param array<string, scalar> $data */
    public function __construct(public Order $order, public string $kind, public array $data = []) {}

    public function envelope(): Envelope
    {
        $seller = $this->order->sale->seller;

        return new Envelope(
            // The choir answers the buyer, the buyer answers the choir.
            replyTo: $this->isForSeller()
                ? ($this->order->email === null ? [] : [new Address($this->order->email, $this->order->name)])
                : [new Address($seller->email, $seller->name)],
            subject: __("tickets::mail.{$this->kind}.subject", $this->words()),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'tickets::mail.notice', with: [
            'order' => $this->order,
            'sale' => $this->order->sale,
            'seller' => $this->order->sale->seller,
            'name' => $this->isForSeller() ? $this->order->sale->seller->name : $this->order->name,
            'isForSeller' => $this->isForSeller(),
            // Squished, because a sentence can be left out.
            'text' => Str::squish(trans_choice("tickets::mail.{$this->kind}.body", (int) ($this->data['count'] ?? 1), $this->words())),
        ]);
    }

    private function isForSeller(): bool
    {
        return str_ends_with($this->kind, '_seller');
    }

    /** @return array<string, scalar> */
    private function words(): array
    {
        $sale = $this->order->sale;
        $words = $this->data;

        if (isset($words['previous'])) {
            $words['previous'] = $sale->when(CarbonImmutable::parse((string) $words['previous']));
        }

        // A sentence that is not true for everybody, or an empty one.
        $only = fn (bool $isTrue, string $key, array $with = []): string => $isTrue ? __('tickets::mail.'.$key, $with) : '';

        return $words + [
            'name' => $this->order->name ?? '',
            'event' => $sale->title(),
            'when' => $sale->when(),
            'number' => $this->order->number(),
            // The bank may have been quicker and taken a part of it.
            'total' => isset($words['owed_cent']) ? Money::display((int) $words['owed_cent'], $this->order->currency) : $this->order->total(),
            'seller' => $sale->seller->name,
            'valid' => __('tickets::mail.moved.'.(($words['all_valid'] ?? true) ? 'valid' : 'some_valid')),
            'refund' => $only($words['is_owed'] ?? false, 'called_off.refund', ['seller' => $sale->seller->name]),
            'good_again' => $only(! $sale->occurrence->isCancelled(), 'refund_failed_seller.good_again', ['event' => $sale->title(), 'when' => $sale->when()]),
            // None when the refund was for no ticket, or for an order that never got any.
            'cancelled' => $only(($words['tickets'] ?? '') !== '', 'refund_came_back_seller.cancelled', ['tickets' => $words['tickets'] ?? '']),
        ];
    }
}

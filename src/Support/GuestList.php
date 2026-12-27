<?php

namespace Goldnead\Tickets\Support;

use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Support\Str;

/**
 * Every ticket with its guest, as a table. For the accounts, and on paper for a
 * door without a network.
 */
class GuestList
{
    public static function write(Sale $sale, string $target): void
    {
        // The door looks at the money for every ticket. Paper cannot, so this
        // is the moment, and not the next run of the scheduler.
        app(Refunds::class)->recover();
        app(Refunds::class)->follow();

        $zone = $sale->occurrence->effectiveTimezone();
        $file = fopen($target, 'w');

        // The mark at the start tells Excel that this is UTF-8, and a German
        // Excel splits at the semicolon.
        fwrite($file, "\u{FEFF}");
        self::row($file, array_map(fn (string $column) => __('tickets::cp.guests.'.$column), [
            'name', 'email', 'type', 'price', 'ticket', 'order', 'status', 'ordered', 'checked_in',
        ]));

        $sale->tickets()->with('order', 'type')
            ->whereIn('status', [TicketStatus::Valid->value, TicketStatus::Cancelled->value])
            ->lazyById(500)
            ->each(fn (Ticket $ticket) => self::row($file, [
                (string) $ticket->order->name,
                (string) $ticket->order->email,
                $ticket->type->name,
                Money::display($ticket->price_cent, $ticket->order->currency),
                $ticket->shortCode(),
                $ticket->order->number(),
                // The door refuses it already, and paper must not say otherwise.
                match (true) {
                    $ticket->status !== TicketStatus::Valid || $ticket->checked_in_at !== null => __('tickets::cp.ticket_status.'.$ticket->status->value),
                    $ticket->refund_requested_at !== null => __('tickets::cp.refund_under_way'),
                    $sale->occurrence->isCancelled() => __('tickets::cp.date_off'),
                    default => __('tickets::cp.ticket_status.valid'),
                },
                (string) $ticket->order->created_at?->copy()->setTimezone($zone)->format('d.m.Y H:i'),
                (string) $ticket->checked_in_at?->copy()->setTimezone($zone)->format('d.m.Y H:i'),
            ]));

        fclose($file);
    }

    public static function filename(Sale $sale): string
    {
        return $sale->occurrence->localStart()->format('Y-m-d').'-'.(Str::slug($sale->title()) ?: 'tickets').'.csv';
    }

    /**
     * @param  resource  $file
     * @param  list<string>  $cells
     */
    private static function row($file, array $cells): void
    {
        // A guest called "=HYPERLINK(…)" would be run by the spreadsheet.
        fputcsv($file, array_map(fn (string $cell) => preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell, $cells), ';', '"', '');
    }
}

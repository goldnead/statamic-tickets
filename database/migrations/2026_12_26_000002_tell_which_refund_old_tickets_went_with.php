<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Version 0.2.0 did not write down which refund a ticket went with.
     *
     * Refunds and tickets of an order are in the same order: the first refund
     * gets the tickets of its kind that were cancelled first. Whatever is left
     * went with a refund that named no tickets, because it was for all of them.
     */
    public function up(): void
    {
        // These two were on the order. A refund that failed can have been for
        // any of its tickets, so all of them wait until somebody has looked.
        DB::table('event_tickets')->whereNull('mailed_at')->update(['mailed_at' => DB::table('ticket_orders')->select('mailed_at')
            ->whereColumn('ticket_orders.id', 'event_tickets.order_id')]);
        DB::table('event_tickets')->where('status', 'valid')->whereNull('cancel_reason')
            ->whereIn('order_id', DB::table('ticket_orders')->where('problem', 'refund_failed')->select('id'))
            ->update(['refund_failed' => true]);

        $orders = DB::table('ticket_orders')->whereNotNull('payment_id')
            ->whereIn('id', DB::table('event_tickets')->where('cancel_reason', 'refunded')->whereNull('refund_id')->select('order_id'))
            ->pluck('payment_id', 'id');

        foreach ($orders as $orderId => $paymentId) {
            // MySQL keeps what was written when an update breaks off. An order
            // is done or it is not, and the next try goes on from there.
            DB::transaction(fn () => $this->order($orderId, $paymentId));
        }
    }

    public function down(): void
    {
        // An order was sent when none of its tickets is still missing.
        DB::table('ticket_orders')->update(['mailed_at' => DB::table('event_tickets')->selectRaw('max(event_tickets.mailed_at)')
            ->whereColumn('event_tickets.order_id', 'ticket_orders.id')]);
        DB::table('ticket_orders')->whereIn('id', DB::table('event_tickets')->where('status', 'valid')->whereNull('mailed_at')->select('order_id'))
            ->update(['mailed_at' => null]);
    }

    private function order(int $orderId, int $paymentId): void
    {
        $tickets = fn () => DB::table('event_tickets')->where('order_id', $orderId)->where('cancel_reason', 'refunded');
        $refunds = DB::table('payment_refunds')->where('payment_id', $paymentId)->whereNull('reversed_at')->orderBy('id')->get(['id', 'lines']);

        foreach ($refunds->whereNotNull('lines') as $refund) {
            foreach (json_decode($refund->lines, true, flags: JSON_THROW_ON_ERROR) as $line) {
                $product = (string) DB::table('payment_items')->where('id', $line['payment_item_id'])->value('product');
                $typeId = DB::table('ticket_types')->where('uuid', Str::after($product, 'ticket:'))->value('id');
                $missing = $line['quantity'] - $tickets()->where('type_id', $typeId)->where('refund_id', $refund->id)->count();
                $ids = $tickets()->where('type_id', $typeId)->whereNull('refund_id')
                    ->orderBy('cancelled_at')->orderByDesc('id')->limit(max(0, $missing))->pluck('id');
                DB::table('event_tickets')->whereIn('id', $ids)->update(['refund_id' => $refund->id]);
            }
        }

        if ($last = $refunds->whereNull('lines')->last()) {
            $tickets()->whereNull('refund_id')->update(['refund_id' => $last->id]);
        }
    }
};

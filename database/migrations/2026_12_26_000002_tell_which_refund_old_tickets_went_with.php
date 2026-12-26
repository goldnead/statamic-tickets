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
        $orders = DB::table('ticket_orders')->whereNotNull('payment_id')
            ->whereIn('id', DB::table('event_tickets')->where('cancel_reason', 'refunded')->whereNull('refund_id')->select('order_id'))
            ->pluck('payment_id', 'id');

        foreach ($orders as $orderId => $paymentId) {
            // MySQL keeps what was written when an update breaks off. An order
            // is done or it is not, and the next try goes on from there.
            DB::transaction(fn () => $this->order($orderId, $paymentId));
        }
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

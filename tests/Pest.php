<?php

use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Tests\ConcurrencyTestCase;
use Goldnead\Tickets\Tests\TestCase;

uses(TestCase::class)->in('Feature');
uses(ConcurrencyTestCase::class)->in('Concurrency');

/** One ticket back, from the payments screen and not from the ticket screen. */
function refundOneOnThePaymentsScreen(Order $order, int $cent = 1500, int $quantity = 1): void
{
    $requests = app(RefundRequests::class);
    $payment = $order->payment();
    $item = $payment->items->firstWhere('amount_cent', $cent);
    $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $item->id, 'quantity' => $quantity]])['token']);
}

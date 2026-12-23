<?php

namespace Goldnead\Tickets\Actions;

use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use Statamic\Actions\Action;

/** Takes the red mark off an order once somebody has dealt with it by hand, or paid an overbooked one back. */
class SettleProblem extends Action
{
    protected static $handle = 'tickets_settle';

    protected $icon = 'checkmark';

    public static function title()
    {
        return __('tickets::cp.action.settle');
    }

    public function visibleTo($item)
    {
        return $item instanceof Order && ($item->problem !== null || $item->status === OrderStatus::Overbooked);
    }

    public function authorize($user, $item)
    {
        return (bool) $user?->can('manage tickets');
    }

    public function buttonText()
    {
        return __('tickets::cp.action.settle');
    }

    public function confirmationText()
    {
        return __('tickets::cp.action.settle_confirm');
    }

    public function run($items, $values)
    {
        $items->each(fn (Order $order) => app(Refunds::class)->done($order));

        return __('tickets::cp.action.settled');
    }
}

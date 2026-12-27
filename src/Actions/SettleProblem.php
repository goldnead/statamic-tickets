<?php

namespace Goldnead\Tickets\Actions;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use RuntimeException;
use Statamic\Actions\Action;

/** Takes the red mark off an order once somebody has dealt with it by hand. */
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
        return $item instanceof Order && $item->problem !== null && ! app(Refunds::class)->isUndecided($item);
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
        return __('tickets::cp.action.settle_confirm', [
            // Every order by its number: the same words on two of them are two debts.
            'problem' => $this->items->map(fn (Order $order) => $order->number().': '.app(Refunds::class)->problem($order))->join(', '),
        ]);
    }

    /** What the question on the screen is about. Something else may go wrong before it is answered. */
    protected function fieldItems()
    {
        return ['seen' => ['type' => 'hidden', 'default' => $this->items->mapWithKeys(fn (Order $order) => [$order->id => $order->state()])->all()]];
    }

    public function run($items, $values)
    {
        $changed = $items->reject(fn (Order $order) => app(Refunds::class)->done($order, $values['seen'][$order->id] ?? null));

        if ($changed->isNotEmpty()) {
            throw new RuntimeException(__('tickets::cp.action.settle_changed', ['orders' => $changed->map->number()->join(', ')]));
        }

        return __('tickets::cp.action.settled');
    }
}

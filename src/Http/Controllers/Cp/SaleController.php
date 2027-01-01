<?php

namespace Goldnead\Tickets\Http\Controllers\Cp;

use Goldnead\Events\Support\Setup;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Jobs\RefundOrder;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Models\TicketType;
use Goldnead\Tickets\Refunds;
use Goldnead\Tickets\Sales;
use Goldnead\Tickets\Support\Forms;
use Goldnead\Tickets\Support\GuestList;
use Goldnead\Tickets\Support\Quote;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\CP\Column;
use Statamic\CP\PublishForm;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every lookup goes through the model's own query. Its brand scope keeps the
 * reader of one brand away from the guest list of another.
 */
class SaleController extends Controller
{
    private const TABLES = ['ticket_sellers', 'ticket_sales', 'ticket_types', 'ticket_orders', 'event_tickets'];

    public function index(): Response
    {
        // The nav item is there as soon as the package is, the tables are not.
        if ($setup = Setup::guard(__('tickets::cp.nav'), ...self::TABLES)) {
            return $setup;
        }

        return Inertia::render('tickets::Sales', [
            // ponytail: all sales in one go, sorted and searched in the browser. Page them on the server past a thousand.
            'sales' => $this->withSold(Sale::query()->with('occurrence', 'seller'))
                ->get()->sortByDesc('occurrence.starts_at')->values()
                ->map(fn (Sale $sale) => [
                    'id' => $sale->id,
                    'title' => $sale->title(),
                    'starts_at' => $sale->occurrence->starts_at->toIso8601String(),
                    'when' => $sale->when(),
                    'seller' => $sale->seller->name,
                    'sold' => (int) $sale->getAttribute('sold'),
                    'capacity' => $sale->capacity,
                    'status' => $this->status($sale),
                    'url' => cp_route('tickets.show', ['ticketSale' => $sale->id]),
                ]),
            'columns' => $this->columns(['title', 'starts_at', 'seller', 'sold', 'status']),
            'createUrl' => Gate::allows('manage tickets') ? cp_route('tickets.create') : null,
            // A sale needs somebody who sells.
            'sellerUrl' => Gate::allows('manage tickets') && Seller::query()->doesntExist() ? cp_route('tickets.sellers.create') : null,
        ]);
    }

    /** @return Response|array<string, mixed> */
    public function show(Request $request, int $ticketSale): Response|array
    {
        // Taken and sold in one query: a purchase between two would show "-1 reserved".
        $sale = $this->withSold(Sale::query()->with('occurrence', 'seller', 'types.sale'))->findOrFail($ticketSale);

        // The listing asks this address again for every search and page.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return $this->orders($request, $sale);
        }

        $url = fn (string $name) => cp_route('tickets.'.$name, ['ticketSale' => $sale->id]);
        $canManage = Gate::allows('manage tickets');
        $valid = Ticket::query()->where('sale_id', $sale->id)->where('status', TicketStatus::Valid->value);
        $sold = (int) $sale->getAttribute('sold');
        $refundable = $this->refundable($sale)->count();

        return Inertia::render('tickets::Sale', [
            'title' => $sale->title(),
            'when' => $sale->when(),
            'place' => $sale->occurrence->locationLine(),
            'seller' => $sale->seller->name,
            'status' => $this->status($sale),
            'figures' => [
                ['label' => __('tickets::cp.sold'), 'value' => $sold.' / '.$sale->capacity],
                ['label' => __('tickets::cp.reserved'), 'value' => $sale->taken - $sold],
                ['label' => __('tickets::cp.free'), 'value' => $sale->free()],
                ['label' => __('tickets::cp.revenue'), 'value' => Money::display(app(Refunds::class)->revenue($sale), Quote::currency())],
                ['label' => __('tickets::cp.checked_in'), 'value' => (clone $valid)->whereNotNull('checked_in_at')->count()],
            ],
            'types' => $sale->types->map(fn (TicketType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'price' => $type->price(),
                'taken' => $type->taken.($type->quota === null ? '' : ' / '.$type->quota),
                'active' => $type->is_active,
            ]),
            'saleUrl' => $sale->url(),
            // The link lets anybody in who has it, so not everybody who may
            // read the numbers gets to see it.
            'doorUrl' => $canManage && $sale->doorIsOpen() ? $sale->doorUrl() : null,
            'ordersUrl' => $url('show'),
            'orderColumns' => $this->orderColumns(),
            'actionUrl' => cp_route('tickets.orders.actions.run'),
            'guestsUrl' => $url('guests'),
            'indexUrl' => cp_route('tickets.index'),
            'editUrl' => $canManage ? $url('edit') : null,
            'renewDoorUrl' => $canManage ? $url('door') : null,
            'deleteUrl' => $canManage && $sale->orders()->doesntExist() ? $url('destroy') : null,
            'refundUrl' => $sale->occurrence->isCancelled() && $refundable > 0 && Gate::allows('refund tickets') ? $url('refund') : null,
            'refundCount' => $refundable,
        ]);
    }

    public function create(): Responsable
    {
        return PublishForm::make(Forms::sale())
            ->title(__('tickets::cp.create_sale'))
            ->icon('media-ticket')
            ->values(['is_open' => true, 'types' => [['name' => __('tickets::cp.default_type'), 'is_active' => true]]])
            ->submittingTo(cp_route('tickets.store'), 'POST');
    }

    /** @return array<string, mixed> */
    public function store(Request $request, Sales $sales): array
    {
        [$attributes, $types] = Forms::saleAttributes(PublishForm::make(Forms::sale())->submit($request->all()));

        $sale = $sales->save(new Sale, $attributes, $types);

        return ['saved' => true, 'redirect' => cp_route('tickets.show', ['ticketSale' => $sale->id])];
    }

    public function edit(int $ticketSale): Responsable
    {
        $sale = $this->find($ticketSale);

        return PublishForm::make(Forms::sale($sale))
            ->title($sale->title())
            ->icon('media-ticket')
            ->values(Forms::saleValues($sale))
            ->submittingTo(cp_route('tickets.update', ['ticketSale' => $sale->id]));
    }

    /** @return array<string, mixed> */
    public function update(Request $request, Sales $sales, int $ticketSale): array
    {
        $sale = $this->find($ticketSale);
        [$attributes, $types] = Forms::saleAttributes(PublishForm::make(Forms::sale($sale))->submit($request->all()));

        $sales->save($sale, $attributes, $types);

        return ['saved' => true, 'redirect' => cp_route('tickets.show', ['ticketSale' => $sale->id])];
    }

    public function destroy(Sales $sales, int $ticketSale): RedirectResponse
    {
        $sales->letGo([$this->find($ticketSale)->occurrence_id]);

        return redirect()->to(cp_route('tickets.index'))->with('success', __('tickets::cp.sale_deleted'));
    }

    /** A new link for the door. The old one stops working at once. */
    public function renewDoor(int $ticketSale): RedirectResponse
    {
        $this->find($ticketSale)->increment('door_version');

        return back()->with('success', __('tickets::cp.door_renewed'));
    }

    public function refundAll(Refunds $refunds, int $ticketSale): RedirectResponse
    {
        $sale = $this->find($ticketSale);

        // For a concert that takes place this would be a very expensive click.
        abort_unless($sale->occurrence->isCancelled(), 409);

        // One refund after the other. An order with one under way keeps its
        // button until somebody presses it again.
        [$waiting, $orders] = $this->refundable($sale)->orderBy('id')->get()
            ->partition(fn (Order $order) => $refunds->hasToWait($order));
        $orders->each(fn (Order $order) => RefundOrder::dispatch($order->id));

        // Called off with people inside. Whether they get their money back as
        // well is for the seller to say.
        $used = $sale->tickets()->where('status', TicketStatus::Valid->value)->where('price_cent', '>', 0)
            ->whereNotNull('checked_in_at')->whereNull('cancel_reason')->whereNull('refund_requested_at')->count();

        return back()->with('success', implode(' ', array_filter([
            $orders->isEmpty() ? null : trans_choice('tickets::cp.refunds_started', $orders->count()),
            $waiting->isEmpty() ? null : trans_choice('tickets::cp.refunds_waiting', $waiting->count()),
            $used === 0 ? null : trans_choice('tickets::cp.refunds_used', $used),
        ])));
    }

    public function guests(int $ticketSale): StreamedResponse
    {
        $sale = $this->find($ticketSale);

        return response()->streamDownload(
            fn () => GuestList::write($sale, 'php://output'),
            GuestList::filename($sale),
            ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * @param  Builder<Sale>  $sales
     * @return Builder<Sale>
     */
    private function withSold(Builder $sales): Builder
    {
        return $sales->withCount(['tickets as sold' => fn ($query) => $query->where('status', TicketStatus::Valid->value)]);
    }

    private function find(int $id): Sale
    {
        return Sale::query()->with('occurrence', 'seller', 'types.sale')->findOrFail($id);
    }

    /** @return Builder<Order> */
    private function refundable(Sale $sale): Builder
    {
        return Order::query()->where('sale_id', $sale->id)->where(fn ($query) => $query
            ->where('status', OrderStatus::Overbooked->value)
            ->orWhereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value)
                ->whereNull('checked_in_at')->whereNull('refund_requested_at')));
    }

    /** @return array{label: string, color: string} */
    private function status(Sale $sale): array
    {
        [$key, $color] = match (true) {
            $sale->occurrence->isCancelled() => ['cancelled', 'red'],
            $sale->occurrence->starts_at->isPast() => ['over', 'default'],
            ! $sale->is_open => ['closed', 'default'],
            $sale->free() === 0 => ['sold_out', 'amber'],
            ! $sale->isOnSale() => ['presale', 'blue'],
            default => ['on_sale', 'green'],
        };

        return ['label' => __('tickets::cp.sale_status.'.$key), 'color' => $color];
    }

    /** @return array<string, mixed> the shape core's listing expects */
    private function orders(Request $request, Sale $sale): array
    {
        $search = trim((string) $request->input('search', ''));
        $sort = in_array($request->input('sort'), ['name', 'total_cent', 'created_at', 'status'], true) ? $request->input('sort') : 'created_at';

        // Reservations nobody paid for are noise here. A search still finds them.
        $page = Order::query()->where('sale_id', $sale->id)
            ->with('tickets.type', 'sale')
            ->when($search === '', fn ($query) => $query->where('status', '!=', OrderStatus::Released->value))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('name', $like = '%'.str_replace(['\\', '%'], '', $search).'%')
                ->orWhereLike('email', $like)
                ->orWhereLike('uuid', str_replace(['\\', '%'], '', $search).'%')))
            ->orderBy($sort, $request->input('order') === 'asc' ? 'asc' : 'desc')->orderByDesc('id')
            ->paginate(max(1, min(500, $request->integer('perPage', (int) config('tickets.cp.per_page', 50)))));

        $returned = app(Refunds::class)->returned($page->getCollection());
        $open = app(Refunds::class)->open($page->getCollection());

        return [
            'data' => array_map(fn (Order $order) => $this->order($order, $returned[$order->id], $open[$order->id] ?? null), $page->items()),
            'meta' => [
                'columns' => $this->orderColumns(),
                'activeFilterBadges' => [],
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
            ],
        ];
    }

    /**
     * @param  bool|null  $isUnderWay  What {@see Refunds::open()} says about this one.
     * @return array<string, mixed>
     */
    private function order(Order $order, int $returned, ?bool $isUnderWay): array
    {
        $valid = $order->tickets->where('status', TicketStatus::Valid);
        // Before 0.2.1 nobody wrote down what had been paid by hand.
        $refunded = $order->status === OrderStatus::Refunded ? $order->total_cent : $returned;

        [$label, $color] = match (true) {
            // Takes a day or two with most providers, and nobody has to do anything.
            $isUnderWay === true => [__('tickets::cp.refund_under_way'), 'blue'],
            // Somebody has to look at these two. The money may be gone, so this
            // one comes before "please refund".
            $isUnderWay === false => [__('tickets::cp.refund_open'), 'red'],
            $order->status === OrderStatus::Overbooked => [$order->sale->occurrence->isCancelled() ? __('tickets::cp.please_refund') : $order->status->label(), 'red'],
            $order->status === OrderStatus::Paid && $valid->isEmpty() => [__('tickets::cp.all_cancelled'), 'default'],
            $order->status === OrderStatus::Paid => [$order->status->label(), 'green'],
            default => [$order->status->label(), 'default'],
        };

        return [
            'id' => $order->id,
            'number' => $order->number(),
            'name' => $order->name ?? __('tickets::cp.erased'),
            'email' => $order->email,
            'tickets' => ($valid->isEmpty() ? $order->tickets : $valid)
                ->countBy(fn (Ticket $ticket) => $ticket->type->name)->map(fn (int $count, string $name) => $count.' × '.$name)->join(', '),
            'checked_in' => $valid->whereNotNull('checked_in_at')->count(),
            'total_cent' => $order->total(),
            'refunded' => $refunded === 0 ? null : __('tickets::cp.refunded', ['amount' => Money::display($refunded, $order->currency)]),
            'created_at' => $order->created_at?->copy()->setTimezone($order->sale->occurrence->effectiveTimezone())->format('d.m.Y H:i'),
            'status' => $label,
            'color' => $color,
            'problem' => app(Refunds::class)->problem($order),
            // Only where "Send tickets again" helps.
            'not_mailed' => $order->status === OrderStatus::Paid && $order->email !== null
                && $valid->contains(fn (Ticket $ticket) => $ticket->mailed_at === null && $ticket->isGood()),
            'url' => $order->url(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function orderColumns(): array
    {
        return $this->columns(['name', 'tickets', 'total_cent', 'created_at', 'status'], unsortable: ['tickets']);
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $unsortable
     * @return list<array<string, mixed>>
     */
    private function columns(array $fields, array $unsortable = []): array
    {
        return array_map(fn (string $field) => Column::make($field)->label(__('tickets::cp.column.'.$field))
            ->sortable(! in_array($field, $unsortable, true))->toArray(), $fields);
    }
}

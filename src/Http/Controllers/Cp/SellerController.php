<?php

namespace Goldnead\Tickets\Http\Controllers\Cp;

use Goldnead\Events\Support\Setup;
use Goldnead\Tickets\Exceptions\MollieRefused;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
use Goldnead\Tickets\Support\Forms;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\CP\Column;
use Statamic\CP\PublishForm;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class SellerController extends Controller
{
    public function index(MollieConnect $connect): Response
    {
        if ($setup = Setup::guard(__('tickets::cp.sellers'), 'ticket_sellers', 'ticket_sales')) {
            return $setup;
        }

        return Inertia::render('tickets::Sellers', [
            'sellers' => Seller::query()->withCount('sales')->orderBy('name')->get()->map(fn (Seller $seller) => [
                'id' => $seller->id,
                'name' => $seller->name,
                'email' => $seller->email,
                'sales' => (int) $seller->getAttribute('sales_count'),
                'account' => $this->account($seller),
                'connectUrl' => $connect->isAvailable() && in_array($seller->accountState(), ['none', 'lost'], true)
                    ? cp_route('tickets.sellers.connect', ['ticketSeller' => $seller->id]) : null,
                'disconnectUrl' => $seller->mollie === null ? null : cp_route('tickets.sellers.disconnect', ['ticketSeller' => $seller->id]),
                'editUrl' => cp_route('tickets.sellers.edit', ['ticketSeller' => $seller->id]),
                // Who has sold something stays: the orders name them.
                'deleteUrl' => $seller->getAttribute('sales_count') > 0 ? null : cp_route('tickets.sellers.destroy', ['ticketSeller' => $seller->id]),
            ]),
            'columns' => array_map(
                fn (string $field) => Column::make($field)->label(__('tickets::cp.column.'.$field))->toArray(),
                ['name', 'email', 'sales', 'account'],
            ),
            'createUrl' => cp_route('tickets.sellers.create'),
        ]);
    }

    public function create(): Responsable
    {
        return $this->form(null)->submittingTo(cp_route('tickets.sellers.store'), 'POST');
    }

    /** @return array<string, mixed> */
    public function store(Request $request): array
    {
        return $this->save(new Seller, $request);
    }

    public function edit(int $ticketSeller): Responsable
    {
        return $this->form(Seller::query()->findOrFail($ticketSeller))
            ->submittingTo(cp_route('tickets.sellers.update', ['ticketSeller' => $ticketSeller]));
    }

    /** @return array<string, mixed> */
    public function update(Request $request, int $ticketSeller): array
    {
        return $this->save(Seller::query()->findOrFail($ticketSeller), $request);
    }

    public function destroy(MollieConnect $connect, int $ticketSeller): RedirectResponse
    {
        $seller = Seller::query()->withCount('sales')->findOrFail($ticketSeller);

        abort_if($seller->getAttribute('sales_count') > 0, 409);

        $back = redirect()->to(cp_route('tickets.sellers.index'));

        try {
            $connect->disconnect($seller);
        } catch (MollieRefused $e) {
            return $back->with('error', $e->getMessage());
        }

        $seller->delete();

        return $back->with('success', __('tickets::cp.seller_deleted'));
    }

    /** Off to Mollie, where the seller agrees. */
    public function connect(MollieConnect $connect, int $ticketSeller): SymfonyResponse
    {
        abort_unless($connect->isAvailable(), 404);

        return Inertia::location($connect->url(Seller::query()->findOrFail($ticketSeller), cp_route('tickets.sellers.index')));
    }

    public function disconnect(MollieConnect $connect, int $ticketSeller): RedirectResponse
    {
        $back = redirect()->to(cp_route('tickets.sellers.index'));

        try {
            $connect->disconnect(Seller::query()->findOrFail($ticketSeller));
        } catch (MollieRefused $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', __('tickets::cp.mollie.disconnected'));
    }

    private function account(Seller $seller): string
    {
        $label = __('tickets::cp.account.'.$seller->accountState(), ['name' => $seller->mollie['name'] ?? '']);

        return $seller->accountState() === 'ready' && MollieConnect::isTest() ? $label.' '.__('tickets::cp.account.test') : $label;
    }

    private function form(?Seller $seller): PublishForm
    {
        return PublishForm::make(Forms::seller())
            ->title($seller->name ?? __('tickets::cp.create_seller'))
            ->icon('media-ticket')
            ->values($seller === null ? [] : $seller->only('name', 'address', 'email', 'phone', 'tax_note') + [
                'uses_site_account' => $seller->payout === Seller::PAYOUT_SITE,
            ]);
    }

    /** @return array<string, mixed> */
    private function save(Seller $seller, Request $request): array
    {
        $values = PublishForm::make(Forms::seller())->submit($request->all());

        $seller->fill([
            'name' => $values['name'],
            'address' => $values['address'],
            'email' => $values['email'],
            'phone' => $values['phone'] ?? null,
            'tax_note' => $values['tax_note'] ?? null,
            'payout' => ($values['uses_site_account'] ?? false) ? Seller::PAYOUT_SITE : null,
        ])->save();

        return ['saved' => true, 'redirect' => cp_route('tickets.sellers.index')];
    }
}

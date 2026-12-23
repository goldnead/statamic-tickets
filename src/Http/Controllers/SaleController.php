<?php

namespace Goldnead\Tickets\Http\Controllers;

use Goldnead\BrandContext\Scopes\BrandScope;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Support\Page;
use Goldnead\Tickets\Support\Quote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Throwable;

class SaleController extends Controller
{
    /**
     * Choosing, and then looking at the order. One address: with a selection in
     * the query it shows the order, without one the choice.
     */
    public function show(Request $request, string $ticketSale): Response
    {
        $sale = $this->find($ticketSale);
        $wanted = $request->query('t');
        $problem = null;

        if (is_array($wanted) && ! $request->boolean('change')) {
            try {
                $quote = Quote::for($sale, $wanted);

                return Page::show('order-form', __('tickets::public.order_title'), [
                    'sale' => $sale, 'seller' => $sale->seller, 'quote' => $quote,
                ]);
            } catch (OrderRefused $e) {
                $problem = $e->getMessage();
            }
        }

        return Page::show('choose', $sale->title(), [
            'sale' => $sale,
            'wanted' => is_array($wanted) ? $wanted : [],
            'problem' => $problem,
        ]);
    }

    public function order(Request $request, string $ticketSale, BoxOffice $office): RedirectResponse
    {
        $sale = $this->find($ticketSale);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'email' => ['required', 'string', 'email', 'max:191'],
            't' => ['required', 'array', 'max:50'],
            'total' => ['required', 'integer'],
        ], attributes: ['name' => __('tickets::public.name'), 'email' => __('tickets::public.email')]);

        try {
            $quote = Quote::for($sale, $input['t']);

            // The button is a promise to pay the amount above it. If that
            // changed since the page was opened, it has to be read again.
            if ($quote->totalCent !== (int) $input['total']) {
                throw OrderRefused::because('price_changed');
            }

            return redirect()->away($office->order($quote, trim($input['name']), trim($input['email']), $request->session()->getId()));
        } catch (OrderRefused $e) {
            return $this->back($sale, $input, $e->getMessage(), $e->link);
        } catch (Throwable $e) {
            // The provider is down or the key is wrong. The seats are free
            // again; the buyer gets a sentence and the log gets the reason.
            report($e);

            return $this->back($sale, $input, __('tickets::public.refused.checkout'));
        }
    }

    /** @param array<string, mixed> $input */
    private function back(Sale $sale, array $input, string $problem, ?string $link = null): RedirectResponse
    {
        return redirect()->to($sale->url(['t' => array_filter($input['t'], is_scalar(...))]))
            ->withInput(['name' => $input['name'], 'email' => $input['email']])
            ->with('tickets.problem', $problem)->with('tickets.link', $link);
    }

    private function find(string $uuid): Sale
    {
        return Sale::query()->withoutGlobalScope(BrandScope::class)
            ->with('types', 'occurrence', 'seller')->where('uuid', $uuid)->firstOrFail()
            ->seenBy(session()->getId());
    }
}

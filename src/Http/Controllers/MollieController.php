<?php

namespace Goldnead\Tickets\Http\Controllers;

use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\Tickets\Exceptions\MollieRefused;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
use Goldnead\Tickets\Support\ConnectedMollie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Throwable;

/** What Mollie sends here: sellers who have agreed, and news about their payments. */
class MollieController extends Controller
{
    public function __construct(private MollieConnect $connect) {}

    public function callback(Request $request): RedirectResponse
    {
        [$seller, $returnTo] = $this->connect->pending($request);
        $code = $request->query('code');

        // They pressed "cancel" at Mollie.
        if (! is_string($code) || $code === '') {
            return redirect()->to($returnTo)->with('error', __('tickets::cp.mollie.not_connected'));
        }

        try {
            $this->connect->connect($seller, $code);
        } catch (MollieRefused $e) {
            return redirect()->to($returnTo)->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return redirect()->to($returnTo)->with('error', __('tickets::cp.mollie.not_connected'));
        }

        return redirect()->to($returnTo)->with('success', __('tickets::cp.mollie.'.($seller->accountState() === 'waiting' ? 'waiting' : 'ready')));
    }

    /** The same as the webhook of statamic-payments, for an account that is not the site's. */
    public function webhook(Request $request, string $ticketSeller): JsonResponse
    {
        $seller = Seller::query()->withoutGlobalScopes()->where('uuid', $ticketSeller)->firstOrFail();
        $id = $request->input('id');

        if (! is_string($id) || $id === '' || strlen($id) > 191) {
            return response()->json(['message' => 'id missing'], 422);
        }

        try {
            app()->makeWith(Fulfilment::class, ['gateway' => new ConnectedMollie($this->connect, $seller)])->handle($id);
        } catch (ProviderUnavailable $e) {
            // Anything but a 200 makes Mollie call again, for about a day.
            Log::warning('statamic-tickets: Mollie could not be asked about a payment; answering 503 so that it calls again.', [
                'seller' => $seller->id, 'provider_id' => $id, 'exception' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'try again later'], 503);
        }

        return response()->json(['received' => true]);
    }
}

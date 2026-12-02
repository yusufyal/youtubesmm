<?php

namespace App\Http\Controllers\Checkout;

use App\Exceptions\RetapaysException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\RetapaysService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RetapaysController extends Controller
{
    public function __construct(private readonly RetapaysService $retapays)
    {
    }

    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
        ]);

        if (! $this->retapays->isReady()) {
            return $this->errorResponse('Payments are temporarily unavailable', 503);
        }

        $order = Order::findOrFail($validated['order_id']);

        // A group is paid as one checkout, always created on its lead (lowest id) order.
        if (! empty($order->group_id)) {
            $order = Order::where('group_id', $order->group_id)->orderBy('id')->first() ?? $order;
        }

        if ($order->user_id && $order->user_id !== $request->user('sanctum')?->id) {
            return $this->errorResponse('Forbidden', 403);
        }

        if ($order->status !== 'pending' || $order->payment_status !== 'pending') {
            return $this->errorResponse('Order is not awaiting payment', 400);
        }

        $returnUrl = rtrim((string) config('app.frontend_url'), '/')
            . '/checkout/complete?order=' . urlencode($order->order_number);

        try {
            $payment = $this->retapays->createCheckout($order, $returnUrl);
        } catch (RetapaysException $e) {
            Log::warning('Retapays checkout failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            // 422 rather than 502: proxies in front of the API (Cloudflare, Railway)
            // may swap a 502 for their own page without CORS headers, so the
            // browser only sees "Failed to fetch" instead of this message.
            return $this->errorResponse('Could not start payment, please try again', 422);
        }

        return $this->successResponse([
            'url' => $payment->metadata['url'] ?? null,
            'amount_eur' => sprintf('%.2f', (float) $payment->amount),
            'amount_usd' => $payment->metadata['amount_usd'] ?? null,
            'rate' => $payment->metadata['rate'] ?? null,
        ], 'Checkout created', 201);
    }

    public function status(Request $request): JsonResponse
    {
        $reference = $request->query('order');

        $payment = is_string($reference) && $reference !== ''
            ? Payment::where('provider', 'retapays')
                ->where('reference', $reference)
                ->orderByDesc('id')
                ->first()
            : null;

        if (! $payment) {
            return $this->errorResponse('Not found', 404);
        }

        $this->retapays->sync($payment, 5);
        $payment->refresh();

        return $this->successResponse(['status' => $this->retapays->buyerStatus($payment)]);
    }

    public function info(): JsonResponse
    {
        $ready = $this->retapays->isReady();

        return $this->successResponse([
            'ready' => $ready,
            'rate' => $ready ? $this->retapays->rate() : null,
        ]);
    }
}

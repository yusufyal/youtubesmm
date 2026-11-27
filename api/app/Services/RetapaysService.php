<?php

namespace App\Services;

use App\Exceptions\RetapaysException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class RetapaysService
{
    private const RETRY_DELAY_MICROSECONDS = 800_000;

    public function isReady(): bool
    {
        return $this->key() !== '' && $this->rate() > 0;
    }

    public function rate(): float
    {
        $rate = Setting::get('usd_eur_rate');

        return is_numeric($rate) ? (float) $rate : 0.0;
    }

    /** USD to EUR, rounded half-up to 2 decimals, formatted with a dot. */
    public function eurAmount(float $usd, float $rate): string
    {
        return sprintf('%.2f', round(round($usd, 2) * $rate, 2, PHP_ROUND_HALF_UP));
    }

    /**
     * Still-pending orders sharing the order's group_id, or just the order itself.
     *
     * @return Collection<int, Order>
     */
    public function groupOrders(Order $order): Collection
    {
        if (empty($order->group_id)) {
            return collect([$order]);
        }

        return Order::where('group_id', $order->group_id)
            ->where('status', 'pending')
            ->where('payment_status', 'pending')
            ->orderBy('id')
            ->get();
    }

    public function createCheckout(Order $order, string $returnUrl): Payment
    {
        if (! $this->isReady()) {
            throw new RetapaysException('Retapays is not configured.');
        }

        $rate = $this->rate();
        $orders = $this->groupOrders($order);
        $usd = (float) $orders->sum(fn (Order $o) => (float) $o->amount);
        $eur = $this->eurAmount($usd, $rate);

        if ((float) $eur <= 0) {
            throw new RetapaysException('Checkout amount must be positive.');
        }

        if ($existing = $this->reusableCheckout($order, $eur)) {
            return $existing;
        }

        $payload = [
            'amount' => $eur,
            'currency' => 'EUR',
            'reference' => $order->order_number,
            'return_url' => $returnUrl,
        ];

        $response = $this->postWithRetry($payload);

        if ($response->status() !== 201) {
            throw new RetapaysException('Retapays rejected the checkout (HTTP ' . $response->status() . ').');
        }

        $body = $response->json();
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        $url = is_array($body) ? ($body['url'] ?? null) : null;

        if (
            ! is_string($id) || $id === ''
            || ($body['status'] ?? null) !== 'open'
            || ! is_string($url) || ! str_starts_with($url, 'https://')
            || ($body['reference'] ?? null) !== $order->order_number
            || ! $this->sameAmount($body['amount'] ?? null, $eur)
            || ($body['currency'] ?? 'EUR') !== 'EUR'
        ) {
            throw new RetapaysException('Unexpected reply from Retapays.');
        }

        return Payment::create([
            'order_id' => $order->id,
            'provider' => 'retapays',
            'reference' => $order->order_number,
            'payment_intent_id' => $id,
            'amount' => $eur,
            'currency' => 'EUR',
            'status' => 'pending',
            'metadata' => [
                'retapays_status' => 'open',
                'rate' => $rate,
                'amount_usd' => round($usd, 2),
                'url' => $url,
                'checked_at' => null,
                'paid_at' => null,
            ],
        ]);
    }

    /** What the buyer-facing status endpoint may reveal. */
    public function buyerStatus(Payment $payment): string
    {
        return match ($payment->status) {
            'completed' => 'paid',
            'processing' => 'review',
            'failed' => 'failed',
            default => 'waiting',
        };
    }

    /**
     * Poll open Retapays payments. Returns [retapays status => count].
     *
     * @return array<string, int>
     */
    public function syncOpen(int $limit = 50): array
    {
        $payments = Payment::where('provider', 'retapays')
            ->whereIn('status', ['pending', 'processing'])
            ->where(function ($q) {
                $q->where('created_at', '>=', now()->subDay())
                    ->orWhere(function ($q) {
                        $q->where('created_at', '>=', now()->subDays(7))
                            ->where('metadata->retapays_status', 'review');
                    });
            })
            ->orderBy('id')
            ->get();

        // Skip recently checked payments and poll the least recently checked first, so
        // skipped ones never use up a slot. Done in PHP: JSON null ordering and string
        // comparison differ between SQLite and MySQL, and the 24 h window keeps this small.
        $cutoff = now()->subSeconds(60);
        $payments = $payments
            ->filter(function (Payment $p) use ($cutoff) {
                $checked = $this->checkedAt($p);

                return $checked === null || $checked->lessThan($cutoff);
            })
            ->sortBy(fn (Payment $p) => [$this->checkedAt($p)?->getTimestamp() ?? 0, $p->id])
            ->take(max(1, $limit));

        $counts = [];
        foreach ($payments as $payment) {
            $status = $this->sync($payment, 60);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    private function checkedAt(Payment $payment): ?Carbon
    {
        $value = $payment->metadata['checked_at'] ?? null;
        if (empty($value)) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Fetch the checkout from Retapays and apply it. Returns the resulting Retapays
     * status, or 'mismatch'. Never throws on HTTP failure.
     */
    public function sync(Payment $payment, int $minGapSeconds = 0): string
    {
        $meta = $payment->metadata ?? [];
        $current = (string) ($meta['retapays_status'] ?? 'open');

        // Settled payments are never re-read or changed.
        if (! in_array($payment->status, ['pending', 'processing'], true)) {
            return $current;
        }

        if ($minGapSeconds > 0 && ! empty($meta['checked_at'])) {
            try {
                if (Carbon::parse($meta['checked_at'])->diffInSeconds(now(), true) < $minGapSeconds) {
                    return $current;
                }
            } catch (\Throwable) {
                // unparsable timestamp: just check again
            }
        }

        $meta['checked_at'] = now()->toIso8601String();

        $body = $this->fetch((string) $payment->payment_intent_id);
        $remote = is_array($body) ? ($body['status'] ?? null) : null;

        if (! in_array($remote, ['open', 'pending', 'paid', 'review', 'cancelled', 'expired'], true)) {
            $payment->update(['metadata' => $meta]);

            return $current;
        }

        $meta['retapays_status'] = $remote;
        if (! empty($body['paid_at']) && is_string($body['paid_at'])) {
            $meta['paid_at'] = $body['paid_at'];
        }

        $result = $remote;

        switch ($remote) {
            case 'open':
            case 'pending':
                $payment->update(['status' => 'pending', 'metadata' => $meta]);
                break;

            case 'review':
                $payment->update(['status' => 'processing', 'metadata' => $meta]);
                break;

            case 'paid':
                if (! $this->matches($payment, $body)) {
                    $meta['retapays_status'] = 'mismatch';
                    $meta['note'] = 'Retapays reported paid but id, reference, amount or currency did not match; order not changed.';
                    $payment->update(['status' => 'failed', 'metadata' => $meta]);
                    Log::warning('Retapays paid checkout does not match stored payment', ['payment_id' => $payment->id]);
                    $result = 'mismatch';
                    break;
                }

                $changed = $this->updateGroupOrders($payment, ['payment_status' => 'completed', 'status' => 'processing']);
                if ($changed === 0) {
                    $meta['note'] = 'Paid at Retapays, but no pending order was left to update (order was not changed).';
                    Log::warning('Retapays payment completed but no pending order to mark paid', ['payment_id' => $payment->id]);
                }
                $payment->update(['status' => 'completed', 'metadata' => $meta]);
                break;

            case 'cancelled':
            case 'expired':
                $payment->update(['status' => 'failed', 'metadata' => $meta]);
                if ($this->isNewestForOrder($payment)) {
                    $this->updateGroupOrders($payment, ['payment_status' => 'failed', 'status' => 'canceled']);
                }
                break;
        }

        return $result;
    }

    private function fetch(string $id): ?array
    {
        try {
            $response = $this->client()->get($this->baseUrl() . '/api/v1/checkout/' . rawurlencode($id));
        } catch (ConnectionException) {
            return null;
        }

        if ($response->status() !== 200) {
            return null;
        }

        $json = $response->json();

        return is_array($json) ? $json : null;
    }

    private function matches(Payment $payment, array $body): bool
    {
        return ($body['id'] ?? null) === $payment->payment_intent_id
            && ($body['reference'] ?? null) === $payment->reference
            && is_string($body['amount'] ?? null)
            && $body['amount'] === sprintf('%.2f', (float) $payment->amount)
            && ($body['currency'] ?? null) === 'EUR';
    }

    private function isNewestForOrder(Payment $payment): bool
    {
        return ! Payment::where('provider', 'retapays')
            ->where('order_id', $payment->order_id)
            ->where('id', '>', $payment->id)
            ->exists();
    }

    /** Single conditional UPDATE on the group's still-pending orders. */
    private function updateGroupOrders(Payment $payment, array $values): int
    {
        $order = $payment->order;
        if (! $order) {
            return 0;
        }

        $query = Order::where('payment_status', 'pending')->where('status', 'pending');
        if (! empty($order->group_id)) {
            $query->where('group_id', $order->group_id);
        } else {
            $query->where('id', $order->id);
        }

        return $query->update($values);
    }

    private function reusableCheckout(Order $order, string $eur): ?Payment
    {
        $latest = Payment::where('provider', 'retapays')
            ->where('order_id', $order->id)
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->first();

        if (
            $latest
            && ($latest->metadata['retapays_status'] ?? null) === 'open'
            && $this->sameAmount($latest->amount, $eur)
        ) {
            return $latest;
        }

        return null;
    }

    private function sameAmount(mixed $a, mixed $b): bool
    {
        return is_numeric($a) && is_numeric($b) && sprintf('%.2f', (float) $a) === sprintf('%.2f', (float) $b);
    }

    /** One retry, same payload, after ~800 ms on connection error, 429 or 503. */
    private function postWithRetry(array $payload): Response
    {
        $response = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = $this->client()->post($this->baseUrl() . '/api/v1/checkout', $payload);
            } catch (ConnectionException $e) {
                if ($attempt === 2) {
                    throw new RetapaysException('Retapays is unreachable.', 0, $e);
                }
                Sleep::usleep(self::RETRY_DELAY_MICROSECONDS);

                continue;
            }

            if ($attempt === 1 && in_array($response->status(), [429, 503], true)) {
                Sleep::usleep(self::RETRY_DELAY_MICROSECONDS);

                continue;
            }

            return $response;
        }

        return $response;
    }

    private function client()
    {
        return Http::withToken($this->key())->acceptJson()->asJson()->timeout(15);
    }

    private function key(): string
    {
        return trim((string) config('services.retapays.key'));
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.retapays.base_url', 'https://retapays.com'), '/');
    }
}

<?php

namespace App\Services;

use App\Exceptions\RetapaysException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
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

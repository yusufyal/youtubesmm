<?php

namespace Tests\Feature\Retapays;

use App\Models\Order;
use App\Models\Package;
use App\Models\Service;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait RetapaysTestHelpers
{
    protected function makePackage(): Package
    {
        $service = Service::first() ?? Service::create([
            'name' => 'YouTube Views',
            'slug' => 'youtube-views',
            'platform' => 'youtube',
            'type' => 'views',
        ]);

        return Package::first() ?? Package::create([
            'service_id' => $service->id,
            'name' => '1000 Views',
            'quantity' => 1000,
            'price' => 10.00,
        ]);
    }

    protected function makeOrder(array $attrs = []): Order
    {
        $package = $this->makePackage();

        return Order::create(array_merge([
            'package_id' => $package->id,
            'guest_email' => 'buyer@example.test',
            'target_link' => 'https://youtube.com/watch?v=abc',
            'quantity' => 1000,
            'amount' => 10.00,
            'status' => 'pending',
            'payment_status' => 'pending',
        ], $attrs));
    }

    /** @return Collection<int, Order> */
    protected function makeGroup(array $amounts): Collection
    {
        $groupId = (string) Str::uuid();

        return collect($amounts)->map(fn ($amount) => $this->makeOrder([
            'group_id' => $groupId,
            'amount' => $amount,
        ]))->values();
    }

    protected function setReady(float $rate = 0.92, string $key = 'rk_test'): void
    {
        config(['services.retapays.key' => $key, 'services.retapays.base_url' => 'https://retapays.com']);
        Setting::set('usd_eur_rate', $rate, 'payment');
        Cache::flush();
    }

    /**
     * Fake the create endpoint. Echoes reference/amount/currency from the request;
     * each call gets the next id (chk_1, chk_2, ...). $overrides replace reply fields.
     */
    protected function fakeCreate(array $overrides = [], int $status = 201): void
    {
        $n = 0;

        Http::fake([
            '*/api/v1/checkout' => function (Request $request) use (&$n, $overrides, $status) {
                $n++;
                $data = $request->data();

                return Http::response(array_merge([
                    'id' => 'chk_' . $n,
                    'status' => 'open',
                    'url' => 'https://retapays.com/pay/chk_' . $n,
                    'reference' => $data['reference'] ?? null,
                    'amount' => $data['amount'] ?? null,
                    'currency' => $data['currency'] ?? null,
                ], $overrides), $status);
            },
        ]);
    }
}

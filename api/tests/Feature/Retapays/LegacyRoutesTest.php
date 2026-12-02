<?php

namespace Tests\Feature\Retapays;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyRoutesTest extends TestCase
{
    use RefreshDatabase;
    use RetapaysTestHelpers;

    public static function legacyRoutes(): array
    {
        return [
            'stripe create-intent' => ['/api/payments/stripe/create-intent'],
            'tap create-charge' => ['/api/payments/tap/create-charge'],
            'demo simulate' => ['/api/payments/demo/simulate'],
            'stripe webhook' => ['/api/payments/stripe/webhook'],
            'tap webhook' => ['/api/payments/tap/webhook'],
        ];
    }

    #[DataProvider('legacyRoutes')]
    public function test_legacy_payment_route_is_gone_and_changes_nothing(string $uri): void
    {
        config(['services.stripe.secret' => null]);
        $order = $this->makeOrder();
        $payment = Payment::create([
            'order_id' => $order->id, 'provider' => 'retapays', 'reference' => $order->order_number,
            'payment_intent_id' => 'chk_1', 'amount' => '9.20', 'currency' => 'EUR', 'status' => 'pending',
            'metadata' => ['retapays_status' => 'open', 'checked_at' => null],
        ]);
        $before = $payment->fresh()->getAttributes();

        $status = $this->postJson($uri, [
            'order_id' => $order->id,
            'id' => 'chk_1',
            'status' => 'CAPTURED',
        ])->status();

        $this->assertContains($status, [404, 405]);
        $order->refresh();
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame(1, Payment::count());
        $this->assertEquals($before, $payment->fresh()->getAttributes());
    }
}

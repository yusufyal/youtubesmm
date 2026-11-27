<?php

namespace Tests\Feature\Retapays;

use App\Models\Order;
use App\Models\Payment;
use App\Services\RetapaysService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SyncTest extends TestCase
{
    use RefreshDatabase;
    use RetapaysTestHelpers;

    private function service(): RetapaysService
    {
        return app(RetapaysService::class);
    }

    private function makePayment(Order $order, array $attrs = [], array $meta = []): Payment
    {
        static $n = 0;
        $n++;

        return Payment::create(array_merge([
            'order_id' => $order->id,
            'provider' => 'retapays',
            'reference' => $order->order_number,
            'payment_intent_id' => 'chk_s' . $n,
            'amount' => '9.20',
            'currency' => 'EUR',
            'status' => 'pending',
            'metadata' => array_merge([
                'retapays_status' => 'open',
                'rate' => 0.92,
                'amount_usd' => 10.00,
                'url' => 'https://retapays.com/pay/x',
                'checked_at' => null,
                'paid_at' => null,
            ], $meta),
        ], $attrs));
    }

    private function fakeGet(Payment $payment, array $overrides = [], int $status = 200): void
    {
        Http::fake([
            '*/api/v1/checkout/*' => Http::response(array_merge([
                'id' => $payment->payment_intent_id,
                'status' => 'open',
                'reference' => $payment->reference,
                'amount' => $payment->amount,
                'currency' => 'EUR',
                'paid_at' => null,
            ], $overrides), $status),
        ]);
    }

    public function test_paid_marks_group_processing(): void
    {
        $this->setReady();
        Queue::fake();
        [$a, $b] = $this->makeGroup([5.00, 5.00])->all();
        $payment = $this->makePayment($a);
        $this->fakeGet($payment, ['status' => 'paid', 'paid_at' => '2026-11-28T10:00:00Z']);

        $result = $this->service()->sync($payment);

        $this->assertSame('paid', $result);
        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && $r->url() === 'https://retapays.com/api/v1/checkout/' . $payment->payment_intent_id
            && $r->hasHeader('Authorization', 'Bearer rk_test'));
        foreach ([$a, $b] as $o) {
            $o->refresh();
            $this->assertSame('completed', $o->payment_status);
            $this->assertSame('processing', $o->status);
        }
        $payment->refresh();
        $this->assertSame('completed', $payment->status);
        $this->assertSame('paid', $payment->metadata['retapays_status']);
        $this->assertSame('2026-11-28T10:00:00Z', $payment->metadata['paid_at']);
        $this->assertNotNull($payment->metadata['checked_at']);
        Queue::assertNothingPushed();
        $this->assertSame('paid', $this->service()->buyerStatus($payment));
    }

    public function test_paid_with_amount_mismatch_does_not_mark_paid(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'paid', 'amount' => '9.21']);

        $this->assertSame('mismatch', $this->service()->sync($payment));

        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('pending', $order->payment_status);
        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertSame('mismatch', $payment->metadata['retapays_status']);
        $this->assertNotEmpty($payment->metadata['note']);
    }

    public function test_paid_with_numeric_amount_form_is_a_mismatch(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'paid', 'amount' => '9.2']);

        $this->assertSame('mismatch', $this->service()->sync($payment));
        $this->assertSame('pending', $order->refresh()->status);
    }

    public function test_paid_with_reference_mismatch_does_not_mark_paid(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'paid', 'reference' => 'OTHER-1']);

        $this->assertSame('mismatch', $this->service()->sync($payment));
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('failed', $payment->refresh()->status);
    }

    public function test_paid_with_id_or_currency_mismatch_does_not_mark_paid(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'paid', 'id' => 'chk_other']);
        $this->assertSame('mismatch', $this->service()->sync($payment));

        $order2 = $this->makeOrder();
        $payment2 = $this->makePayment($order2);
        $this->fakeGet($payment2, ['status' => 'paid', 'currency' => 'USD']);
        $this->assertSame('mismatch', $this->service()->sync($payment2));

        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('pending', $order2->refresh()->status);
    }

    public function test_late_paid_does_not_touch_canceled_order(): void
    {
        $this->setReady();
        Log::spy();
        $order = $this->makeOrder(['status' => 'canceled', 'payment_status' => 'failed']);
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'paid']);

        $this->assertSame('paid', $this->service()->sync($payment));

        $order->refresh();
        $this->assertSame('canceled', $order->status);
        $this->assertSame('failed', $order->payment_status);
        $payment->refresh();
        $this->assertSame('completed', $payment->status);
        $this->assertNotEmpty($payment->metadata['note']);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_review_keeps_order_pending(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGet($payment, ['status' => 'review']);

        $this->assertSame('review', $this->service()->sync($payment));

        $payment->refresh();
        $this->assertSame('processing', $payment->status);
        $this->assertSame('review', $payment->metadata['retapays_status']);
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('review', $this->service()->buyerStatus($payment));
    }

    #[DataProvider('endedStatuses')]
    public function test_cancelled_and_expired_cancel_pending_orders(string $status): void
    {
        $this->setReady();
        [$a, $b] = $this->makeGroup([5.00, 5.00])->all();
        $payment = $this->makePayment($a);
        $this->fakeGet($payment, ['status' => $status]);

        $this->assertSame($status, $this->service()->sync($payment));

        foreach ([$a, $b] as $o) {
            $o->refresh();
            $this->assertSame('failed', $o->payment_status);
            $this->assertSame('canceled', $o->status);
        }
        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertSame($status, $payment->metadata['retapays_status']);
        $this->assertSame('failed', $this->service()->buyerStatus($payment));
    }

    public static function endedStatuses(): array
    {
        return ['cancelled' => ['cancelled'], 'expired' => ['expired']];
    }

    public function test_superseded_checkout_expiring_leaves_orders_pending(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $old = $this->makePayment($order);
        $this->makePayment($order, [], ['rate' => 0.95]);
        $this->fakeGet($old, ['status' => 'expired']);

        $this->assertSame('expired', $this->service()->sync($old));

        $this->assertSame('failed', $old->refresh()->status);
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('pending', $order->payment_status);
    }

    public function test_open_changes_nothing(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        foreach (['open', 'pending'] as $status) {
            $payment = $this->makePayment($order);
            Http::swap(new \Illuminate\Http\Client\Factory());
            $this->fakeGet($payment, ['status' => $status]);
            $this->assertSame($status, $this->service()->sync($payment));
            $payment->refresh();
            $this->assertSame('pending', $payment->status);
            $this->assertSame('pending', $order->refresh()->status);
            $this->assertSame('waiting', $this->service()->buyerStatus($payment));
            $this->assertNotNull($payment->metadata['checked_at']);
            $this->assertSame($status, $payment->metadata['retapays_status']);
        }
    }

    public function test_http_failure_leaves_payment_unchanged(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);

        Http::fake(['*' => Http::response(['error' => 'x'], 500)]);
        $this->assertSame('open', $this->service()->sync($payment));
        $payment->refresh();
        $this->assertSame('pending', $payment->status);
        $this->assertNotNull($payment->metadata['checked_at']);

        $payment->forceFill(['metadata' => array_merge($payment->metadata, ['checked_at' => null])])->save();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->assertSame('open', $this->service()->sync($payment));
        $payment->refresh();
        $this->assertSame('pending', $payment->status);
        $this->assertSame('open', $payment->metadata['retapays_status']);
        $this->assertNotNull($payment->metadata['checked_at']);
        $this->assertSame('pending', $order->refresh()->status);
    }

    /** Another process completes the payment while our GET is in flight. */
    private function fakeGetAfterConcurrentPaid(Payment $payment, Order $order, string $remoteStatus): void
    {
        Http::fake([
            '*/api/v1/checkout/*' => function () use ($payment, $order, $remoteStatus) {
                Payment::whereKey($payment->id)->update([
                    'status' => 'completed',
                    'metadata' => json_encode(['retapays_status' => 'paid', 'checked_at' => now()->toIso8601String()]),
                ]);
                Order::whereKey($order->id)->update(['payment_status' => 'completed', 'status' => 'processing']);

                return Http::response([
                    'id' => $payment->payment_intent_id,
                    'status' => $remoteStatus,
                    'reference' => $payment->reference,
                    'amount' => $payment->amount,
                    'currency' => 'EUR',
                    'paid_at' => null,
                ], 200);
            },
        ]);
    }

    public function test_stale_open_does_not_revert_concurrently_completed_payment(): void
    {
        $this->setReady();
        Log::spy();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGetAfterConcurrentPaid($payment, $order, 'open');

        $this->assertSame('paid', $this->service()->sync($payment));

        $payment->refresh();
        $this->assertSame('completed', $payment->status);
        $this->assertSame('paid', $payment->metadata['retapays_status']);
        $this->assertArrayNotHasKey('note', $payment->metadata);
        $this->assertSame('completed', $order->refresh()->payment_status);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_concurrent_paid_writes_no_false_note(): void
    {
        $this->setReady();
        Log::spy();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGetAfterConcurrentPaid($payment, $order, 'paid');

        $this->assertSame('paid', $this->service()->sync($payment));

        $payment->refresh();
        $this->assertSame('completed', $payment->status);
        $this->assertArrayNotHasKey('note', $payment->metadata);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_stale_expired_does_not_cancel_concurrently_paid_order(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->fakeGetAfterConcurrentPaid($payment, $order, 'expired');

        $this->assertSame('paid', $this->service()->sync($payment));

        $this->assertSame('completed', $payment->refresh()->status);
        $order->refresh();
        $this->assertSame('completed', $order->payment_status);
        $this->assertSame('processing', $order->status);
    }

    public function test_min_gap_skips_recent_check(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order, [], ['checked_at' => now()->subSeconds(2)->toIso8601String()]);
        Http::fake();

        $this->assertSame('open', $this->service()->sync($payment, 5));

        Http::assertNothingSent();
    }

    public function test_terminal_payment_is_not_refetched(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        $payment = $this->makePayment($order, ['status' => 'completed'], ['retapays_status' => 'paid']);
        Http::fake();

        $this->assertSame('paid', $this->service()->sync($payment));
        Http::assertNothingSent();
    }

    public function test_buyer_status_waiting_for_pending(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makePayment($order);
        $this->assertSame('waiting', $this->service()->buyerStatus($payment));
    }
}

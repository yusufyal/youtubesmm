<?php

namespace Tests\Feature\Retapays;

use App\Exceptions\RetapaysException;
use App\Models\Payment;
use App\Services\RetapaysService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CreateCheckoutTest extends TestCase
{
    use RefreshDatabase;
    use RetapaysTestHelpers;

    private const RETURN_URL = 'https://shop.test/checkout/complete';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function service(): RetapaysService
    {
        return app(RetapaysService::class);
    }

    public function test_creates_checkout_with_server_amount(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $order = $this->makeOrder(['amount' => 10.00]);

        $payment = $this->service()->createCheckout($order, self::RETURN_URL);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) use ($order) {
            return $r->method() === 'POST'
                && $r->url() === 'https://retapays.com/api/v1/checkout'
                && $r->hasHeader('Authorization', 'Bearer rk_test')
                && $r['amount'] === '9.20'
                && $r['currency'] === 'EUR'
                && $r['reference'] === $order->order_number
                && $r['return_url'] === self::RETURN_URL;
        });
        $this->assertSame('retapays', $payment->provider);
        $this->assertSame($order->id, $payment->order_id);
        $this->assertSame($order->order_number, $payment->reference);
        $this->assertSame('chk_1', $payment->payment_intent_id);
        $this->assertSame('9.20', $payment->amount);
        $this->assertSame('EUR', $payment->currency);
        $this->assertSame('pending', $payment->status);
        $this->assertSame('open', $payment->metadata['retapays_status']);
        $this->assertSame('https://retapays.com/pay/chk_1', $payment->metadata['url']);
        $this->assertEquals(0.92, $payment->metadata['rate']);
        $this->assertEquals(10.00, $payment->metadata['amount_usd']);
        $this->assertNull($payment->metadata['checked_at']);
        $this->assertNull($payment->metadata['paid_at']);
    }

    public function test_group_amount_is_sum_of_pending_orders(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $orders = $this->makeGroup([10.00, 5.55]);

        $this->service()->createCheckout($orders[0], self::RETURN_URL);

        Http::assertSent(fn (Request $r) => $r['amount'] === '14.31');
    }

    public function test_group_ignores_non_pending_orders(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $orders = $this->makeGroup([10.00, 5.55]);
        $orders[1]->update(['status' => 'canceled']);

        $this->service()->createCheckout($orders[0], self::RETURN_URL);

        Http::assertSent(fn (Request $r) => $r['amount'] === '9.20');
    }

    public function test_rounds_half_up(): void
    {
        $this->setReady(0.5);
        $this->fakeCreate();
        $order = $this->makeOrder(['amount' => 1.25]);

        $this->service()->createCheckout($order, self::RETURN_URL);

        Http::assertSent(fn (Request $r) => $r['amount'] === '0.63');
    }

    public function test_retries_once_on_503(): void
    {
        $this->setReady(0.92);
        $calls = 0;
        Http::fake([
            '*/api/v1/checkout' => function (Request $r) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    return Http::response(['error' => 'unavailable'], 503);
                }

                return Http::response([
                    'id' => 'chk_1',
                    'status' => 'open',
                    'url' => 'https://retapays.com/pay/chk_1',
                    'reference' => $r['reference'],
                    'amount' => $r['amount'],
                    'currency' => $r['currency'],
                ], 201);
            },
        ]);
        $order = $this->makeOrder();

        $payment = $this->service()->createCheckout($order, self::RETURN_URL);

        Http::assertSentCount(2);
        $this->assertSame('chk_1', $payment->payment_intent_id);
        $this->assertSame(1, Payment::count());
    }

    public function test_gives_up_after_one_retry(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate([], 503);
        $order = $this->makeOrder();

        try {
            $this->service()->createCheckout($order, self::RETURN_URL);
            $this->fail('Expected RetapaysException');
        } catch (RetapaysException) {
            // expected
        }

        Http::assertSentCount(2);
        $this->assertSame(0, Payment::count());
    }

    /** Fake GET /checkout/{id} replying with the given Retapays status. */
    private function fakeGetStatus(string $status): void
    {
        Http::fake([
            '*/api/v1/checkout/*' => Http::response(['status' => $status], 200),
        ]);
    }

    private function posts(): int
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'POST')->count();
    }

    public function test_reuses_open_checkout_for_same_amount(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $this->fakeGetStatus('open');
        $order = $this->makeOrder();

        $first = $this->service()->createCheckout($order, self::RETURN_URL);
        $second = $this->service()->createCheckout($order, self::RETURN_URL);

        $this->assertSame(1, $this->posts());
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_ends_with($r->url(), '/api/v1/checkout/' . $first->payment_intent_id));
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::count());
    }

    public function test_does_not_reuse_checkout_that_expired_at_retapays(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $this->fakeGetStatus('expired');
        $order = $this->makeOrder();

        $first = $this->service()->createCheckout($order, self::RETURN_URL);

        // The expired checkout was the newest one, so sync cancels the order; no new
        // checkout is started for an order that is no longer awaiting payment.
        try {
            $this->service()->createCheckout($order->fresh(), self::RETURN_URL);
            $this->fail('Expected RetapaysException');
        } catch (RetapaysException) {
        }

        $this->assertSame(1, $this->posts());
        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame(1, Payment::count());
    }

    public function test_does_not_reuse_or_recreate_checkout_already_paid(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        Http::fake([
            '*/api/v1/checkout/*' => function () {
                $p = Payment::latest('id')->firstOrFail();

                return Http::response([
                    'id' => $p->payment_intent_id, 'status' => 'paid', 'reference' => $p->reference,
                    'amount' => '9.20', 'currency' => 'EUR',
                ], 200);
            },
        ]);
        $order = $this->makeOrder();
        $first = $this->service()->createCheckout($order, self::RETURN_URL);

        try {
            $this->service()->createCheckout($order->fresh(), self::RETURN_URL);
            $this->fail('Expected RetapaysException');
        } catch (RetapaysException) {
        }

        $this->assertSame(1, $this->posts());
        $this->assertSame('completed', $first->fresh()->status);
        $this->assertSame('completed', $order->fresh()->payment_status);
    }

    public function test_new_checkout_when_rate_changed(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $order = $this->makeOrder();

        $first = $this->service()->createCheckout($order, self::RETURN_URL);
        $this->setReady(0.95);
        $second = $this->service()->createCheckout($order, self::RETURN_URL);

        Http::assertSentCount(2);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, Payment::count());
        $this->assertSame('9.50', $second->amount);
    }

    public function test_not_ready_throws(): void
    {
        $this->setReady(0.92, '');
        Http::fake();
        $order = $this->makeOrder();

        try {
            $this->service()->createCheckout($order, self::RETURN_URL);
            $this->fail('Expected RetapaysException');
        } catch (RetapaysException) {
            // expected
        }

        Http::assertNothingSent();
    }

    public function test_not_ready_without_rate(): void
    {
        $this->setReady(0.0);

        $this->assertFalse($this->service()->isReady());
    }

    public function test_ready_with_key_and_rate(): void
    {
        $this->setReady(0.92);

        $this->assertTrue($this->service()->isReady());
        $this->assertSame(0.92, $this->service()->rate());
    }

    public function test_bad_reply_throws(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate(['amount' => '9.21']);
        $order = $this->makeOrder();

        try {
            $this->service()->createCheckout($order, self::RETURN_URL);
            $this->fail('Expected RetapaysException');
        } catch (RetapaysException) {
            // expected
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_non_https_url_in_reply_throws(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate(['url' => 'http://evil.test/pay']);
        $order = $this->makeOrder();

        $this->expectException(RetapaysException::class);
        $this->service()->createCheckout($order, self::RETURN_URL);
    }
}

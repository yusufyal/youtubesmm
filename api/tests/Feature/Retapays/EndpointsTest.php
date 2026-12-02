<?php

namespace Tests\Feature\Retapays;

use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class EndpointsTest extends TestCase
{
    use RefreshDatabase;
    use RetapaysTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['app.frontend_url' => 'https://shop.test']);
    }

    private function makeUser(string $role = 'customer'): User
    {
        return User::create([
            'name' => 'U ' . $role,
            'email' => $role . uniqid() . '@example.test',
            'password' => 'secret-pass-123',
            'role' => $role,
        ]);
    }

    public function test_checkout_returns_url(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $order = $this->makeOrder(['amount' => 10.00]);

        $this->postJson('/api/payments/retapays/checkout', [
            'order_id' => $order->id,
            'return_url' => 'https://evil.test/steal',
        ])->assertStatus(201)
            ->assertJsonPath('data.url', 'https://retapays.com/pay/chk_1')
            ->assertJsonPath('data.amount_eur', '9.20')
            ->assertJsonPath('data.amount_usd', 10)
            ->assertJsonPath('data.rate', 0.92);

        Http::assertSent(fn (Request $r) => ($r->data()['return_url'] ?? null)
            === 'https://shop.test/checkout/complete?order=' . urlencode($order->order_number));
    }

    public function test_checkout_503_when_not_ready(): void
    {
        $this->setReady(0.0);
        $order = $this->makeOrder();

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Payments are temporarily unavailable');
    }

    public function test_checkout_400_when_already_paid(): void
    {
        $this->setReady();
        $this->fakeCreate();
        $order = $this->makeOrder(['payment_status' => 'completed', 'status' => 'processing']);

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_checkout_403_for_other_users_order(): void
    {
        $this->setReady();
        $this->fakeCreate();
        $owner = $this->makeUser('customer');
        $other = $this->makeUser('customer');
        $order = $this->makeOrder(['user_id' => $owner->id]);

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(403);
        $this->assertSame(0, Payment::count());
    }

    public function test_checkout_403_for_guest_on_user_order(): void
    {
        $this->setReady();
        $this->fakeCreate();
        $owner = $this->makeUser('customer');
        $order = $this->makeOrder(['user_id' => $owner->id]);

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(403);
    }

    public function test_checkout_422_on_retapays_error(): void
    {
        $this->setReady();
        $this->fakeCreate([], 500);
        $order = $this->makeOrder();

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Could not start payment, please try again');
    }

    public function test_checkout_logs_retapays_error_code(): void
    {
        $this->setReady();
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response(
                ['error' => ['code' => 'checkout_api_not_enabled', 'message' => 'Site not enabled']],
                403,
            ),
        ]);
        \Illuminate\Support\Facades\Log::spy();
        $order = $this->makeOrder();

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $order->id])
            ->assertStatus(422);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'Retapays checkout failed'
                && $context['error'] === 'Retapays rejected the checkout (HTTP 403, checkout_api_not_enabled): Site not enabled')
            ->once();
    }

    public function test_checkout_uses_group_lead_order_for_non_lead_member(): void
    {
        $this->setReady(0.92);
        $this->fakeCreate();
        $group = $this->makeGroup([10.00, 5.00]);
        $lead = $group->sortBy('id')->first();
        $other = $group->sortByDesc('id')->first();

        $this->postJson('/api/payments/retapays/checkout', ['order_id' => $other->id])
            ->assertStatus(201)
            ->assertJsonPath('data.amount_eur', '13.80');

        $payment = Payment::firstOrFail();
        $this->assertSame($lead->id, $payment->order_id);
        $this->assertSame($lead->order_number, $payment->reference);
    }

    public function test_checkout_422_for_missing_order(): void
    {
        $this->setReady();
        $this->postJson('/api/payments/retapays/checkout', ['order_id' => 999999])
            ->assertStatus(422);
    }

    public function test_status_returns_only_status_field(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        Payment::create([
            'order_id' => $order->id, 'provider' => 'retapays', 'reference' => $order->order_number,
            'payment_intent_id' => 'chk_1', 'amount' => '9.20', 'currency' => 'EUR', 'status' => 'completed',
            'metadata' => ['retapays_status' => 'paid', 'checked_at' => now()->toIso8601String()],
        ]);

        $response = $this->getJson('/api/payments/retapays/status?order=' . urlencode($order->order_number))
            ->assertOk();
        $this->assertSame(['status' => 'paid'], $response->json('data'));
    }

    public function test_status_syncs_paid_and_marks_order_processing(): void
    {
        $this->setReady();
        \Illuminate\Support\Facades\Queue::fake();
        $order = $this->makeOrder();
        $payment = Payment::create([
            'order_id' => $order->id, 'provider' => 'retapays', 'reference' => $order->order_number,
            'payment_intent_id' => 'chk_e2e', 'amount' => '9.20', 'currency' => 'EUR', 'status' => 'pending',
            'metadata' => ['retapays_status' => 'open', 'checked_at' => null],
        ]);
        Http::fake([
            '*/api/v1/checkout/chk_e2e' => Http::response([
                'id' => 'chk_e2e', 'status' => 'paid', 'reference' => $order->order_number,
                'amount' => '9.20', 'currency' => 'EUR', 'paid_at' => '2026-11-28T10:00:00Z',
            ], 200),
        ]);

        $this->getJson('/api/payments/retapays/status?order=' . urlencode($order->order_number))
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $order->refresh();
        $this->assertSame('completed', $order->payment_status);
        $this->assertSame('processing', $order->status);
        $this->assertSame('completed', $payment->fresh()->status);
    }

    public function test_status_uses_newest_payment_for_reference(): void
    {
        $this->setReady();
        $order = $this->makeOrder();
        foreach (['failed', 'pending'] as $i => $status) {
            Payment::create([
                'order_id' => $order->id, 'provider' => 'retapays', 'reference' => $order->order_number,
                'payment_intent_id' => 'chk_' . ($i + 1), 'amount' => '9.20', 'currency' => 'EUR', 'status' => $status,
                'metadata' => ['retapays_status' => 'open', 'checked_at' => now()->toIso8601String()],
            ]);
        }

        $this->getJson('/api/payments/retapays/status?order=' . urlencode($order->order_number))
            ->assertOk()->assertJsonPath('data.status', 'waiting');
    }

    public function test_status_404_for_unknown_order(): void
    {
        $this->getJson('/api/payments/retapays/status?order=NOPE-1')
            ->assertStatus(404)->assertJsonPath('message', 'Not found');
        $this->getJson('/api/payments/retapays/status')->assertStatus(404);
    }

    public function test_status_404_for_order_without_retapays_payment(): void
    {
        $order = $this->makeOrder();
        Payment::create([
            'order_id' => $order->id, 'provider' => 'stripe', 'reference' => $order->order_number,
            'payment_intent_id' => 'pi_1', 'amount' => '10.00', 'currency' => 'USD', 'status' => 'completed',
        ]);

        $this->getJson('/api/payments/retapays/status?order=' . urlencode($order->order_number))
            ->assertStatus(404)->assertJsonPath('message', 'Not found');
    }

    public function test_status_throttle_is_per_forwarded_client_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->withHeader('X-Forwarded-For', '203.0.113.1')
                ->getJson('/api/payments/retapays/status?order=NOPE-1')
                ->assertStatus(404);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', '203.0.113.1')
            ->getJson('/api/payments/retapays/status?order=NOPE-1')
            ->assertStatus(429);

        // Same proxy, different visitor: own bucket.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', '203.0.113.2')
            ->getJson('/api/payments/retapays/status?order=NOPE-1')
            ->assertStatus(404);
    }

    public function test_info_ready_and_not_ready(): void
    {
        $this->setReady(0.92);
        $this->getJson('/api/payments/retapays/info')
            ->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.rate', 0.92);

        $this->setReady(0.0);
        $this->getJson('/api/payments/retapays/info')
            ->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.rate', null);
    }

    public function test_confirm_payment_route_is_gone(): void
    {
        $order = $this->makeOrder();

        $status = $this->postJson('/api/checkout/confirm-payment', ['order_id' => $order->id])->status();
        $this->assertContains($status, [404, 405]);
        $order->refresh();
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);
    }

    public function test_admin_can_save_rate(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/settings', ['settings' => ['usd_eur_rate' => 0.92]])
            ->assertOk();

        $this->assertEquals(0.92, Setting::get('usd_eur_rate'));
        $this->assertSame('payment', Setting::where('key', 'usd_eur_rate')->value('group'));
    }

    public static function invalidRates(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'empty' => [''], 'text' => ['abc'], 'null' => [null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRates')]
    public function test_admin_cannot_save_rate_that_is_not_positive(mixed $rate): void
    {
        $admin = $this->makeUser('admin');
        Setting::set('usd_eur_rate', 0.92, 'payment');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/settings', ['settings' => ['site_name' => 'Changed', 'usd_eur_rate' => $rate]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'USD to EUR rate must be greater than 0');

        $this->assertEquals(0.92, Setting::get('usd_eur_rate'));
        $this->assertNotSame('Changed', Setting::get('site_name'));
    }

    public function test_admin_cannot_save_zero_rate_in_list_form(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/settings', ['settings' => [['key' => 'usd_eur_rate', 'value' => '0', 'group' => 'payment']]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'USD to EUR rate must be greater than 0');
    }
}

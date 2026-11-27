<?php

namespace Tests\Feature\Retapays;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckCommandTest extends TestCase
{
    use RefreshDatabase;
    use RetapaysTestHelpers;

    private function pay(string $id, string $status, string $retapays, int $hoursAgo): Payment
    {
        $order = $this->makeOrder();
        $p = Payment::create([
            'order_id' => $order->id,
            'provider' => 'retapays',
            'reference' => $order->order_number,
            'payment_intent_id' => $id,
            'amount' => '9.20',
            'currency' => 'EUR',
            'status' => $status,
            'metadata' => ['retapays_status' => $retapays, 'checked_at' => null, 'paid_at' => null],
        ]);
        $p->forceFill(['created_at' => now()->subHours($hoursAgo)])->save();

        return $p;
    }

    public function test_command_syncs_open_payments_only(): void
    {
        $this->setReady();
        $fresh = $this->pay('chk_fresh', 'pending', 'open', 1);
        $this->pay('chk_old', 'pending', 'open', 48);
        $this->pay('chk_review', 'processing', 'review', 72);
        $this->pay('chk_done', 'completed', 'paid', 1);

        Http::fake(function ($request) {
            $id = basename($request->url());

            return Http::response([
                'id' => $id,
                'status' => $id === 'chk_review' ? 'review' : 'open',
                'reference' => 'x',
                'amount' => '9.20',
                'currency' => 'EUR',
            ], 200);
        });

        $this->artisan('retapays:check')
            ->expectsOutputToContain('open: 1')
            ->expectsOutputToContain('review: 1')
            ->assertExitCode(0);

        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/chk_fresh'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/chk_review'));
        $this->assertNotNull($fresh->refresh()->metadata['checked_at']);
    }

    public function test_command_exits_zero_when_retapays_is_down(): void
    {
        $this->setReady();
        $this->pay('chk_a', 'pending', 'open', 1);
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->artisan('retapays:check')->assertExitCode(0);
    }
}

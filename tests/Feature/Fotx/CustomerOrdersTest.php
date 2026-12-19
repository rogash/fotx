<?php

namespace Tests\Feature\Fotx;

use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_account_does_not_see_orders_made_with_its_email(): void
    {
        $customer = User::factory()->unverified()->create(['role' => 'customer', 'email' => 'cliente@fotx.test']);
        $order = $this->order('cliente@fotx.test', 'paid');

        $this->actingAs($customer)
            ->get(route('customer.orders.index'))
            ->assertOk()
            ->assertSee('Confirme seu e-mail para ver suas compras')
            ->assertSee(route('verification.notice'))
            ->assertDontSee($order->public_id)
            ->assertDontSee($order->download_token);

        $this->assertSame(route('customer.orders.index'), session('url.intended'));
    }

    public function test_verified_account_sees_only_its_paid_orders(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'email' => 'cliente@fotx.test']);
        $paid = $this->order('cliente@fotx.test', 'paid');
        $pending = $this->order('cliente@fotx.test', 'pending');
        $someone_else = $this->order('outra@fotx.test', 'paid');

        $this->actingAs($customer)
            ->get(route('customer.orders.index'))
            ->assertOk()
            ->assertSee($paid->public_id)
            ->assertSee(route('orders.downloads', [$paid, $paid->download_token]))
            ->assertDontSee($pending->public_id)
            ->assertDontSee($someone_else->public_id)
            ->assertDontSee('Confirme seu e-mail');
    }

    private function order(string $buyer_email, string $status): Order
    {
        return Order::query()->create([
            'event_id' => Event::factory()->create()->id,
            'buyer_email' => $buyer_email,
            'total_amount' => 20,
            'status' => $status,
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-'.$status,
        ]);
    }
}

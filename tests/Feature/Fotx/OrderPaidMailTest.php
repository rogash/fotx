<?php

namespace Tests\Feature\Fotx;

use App\Mail\OrderPaidMail;
use App\Models\Event;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OrderPaidMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_mock_approval_queues_one_email_with_downloads_link(): void
    {
        Mail::fake();
        $order = $this->create_order('mock');

        $this->post(route('payments.mock.approve', [$order, $order->download_token]))->assertRedirect();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(OrderPaidMail::class, function (OrderPaidMail $mail) use ($order): bool {
            $mail->assertTo('cliente@fotx.test');
            $mail->assertSeeInHtml(route('orders.downloads', [$order, $order->download_token]));
            $mail->assertSeeInHtml($order->public_id);
            $mail->assertSeeInHtml('R$ 20,00');

            return true;
        });
    }

    public function test_repeated_webhook_does_not_resend_email(): void
    {
        Mail::fake();
        $this->configure_mercado_pago();
        $order = $this->create_order('mercado_pago');
        Http::fake([
            'api.mercadopago.com/v1/payments/*' => Http::response([
                'id' => 987654,
                'status' => 'approved',
                'currency_id' => 'BRL',
                'external_reference' => $order->public_id,
                'transaction_amount' => 20,
            ]),
        ]);

        $this->send_mercado_pago_webhook('987654')->assertOk();
        $this->send_mercado_pago_webhook('987654')->assertOk();

        $this->assertSame('paid', $order->refresh()->status);
        Mail::assertQueuedCount(1);
    }

    public function test_unapproved_order_does_not_send_email(): void
    {
        Mail::fake();
        $this->configure_mercado_pago();
        $order = $this->create_order('mercado_pago');
        Http::fake([
            'api.mercadopago.com/v1/payments/*' => Http::response([
                'id' => 987654,
                'status' => 'rejected',
                'currency_id' => 'BRL',
                'external_reference' => $order->public_id,
                'transaction_amount' => 20,
            ]),
        ]);

        $this->send_mercado_pago_webhook('987654')->assertOk();

        $this->assertSame('pending', $order->refresh()->status);
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    private function create_order(string $provider): Order
    {
        return Order::query()->create([
            'event_id' => Event::factory()->create()->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'pending',
            'payment_provider' => $provider,
            'payment_reference' => 'PREF-123',
        ]);
    }

    private function configure_mercado_pago(): void
    {
        config([
            'fotx.payment_gateway' => 'mercado_pago',
            'fotx.mercado_pago_access_token' => 'token-teste',
            'fotx.mercado_pago_webhook_secret' => 'segredo-teste',
        ]);
    }

    private function send_mercado_pago_webhook(string $payment_id): TestResponse
    {
        $timestamp = '1742505638683';
        $request_id = 'req-'.$payment_id;
        $hash = hash_hmac('sha256', "id:{$payment_id};request-id:{$request_id};ts:{$timestamp};", 'segredo-teste');

        return $this->postJson(
            route('payments.mercado-pago.webhook').'?data.id='.$payment_id.'&type=payment',
            ['type' => 'payment', 'data' => ['id' => $payment_id]],
            ['x-signature' => "ts={$timestamp},v1={$hash}", 'x-request-id' => $request_id],
        );
    }
}

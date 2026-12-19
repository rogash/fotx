<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Mail\OrderPaidMail;
use App\Mail\PaidCancelledOrderAlertMail;
use App\Models\Order;
use App\Models\User;
use App\Services\EventAnalyticsService;
use App\Services\Payments\MercadoPagoPaymentGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PaymentController extends Controller
{
    public function approve_mock(Order $order, string $download_token, EventAnalyticsService $analytics): RedirectResponse
    {
        abort_if(app()->isProduction() || config('fotx.payment_gateway') !== 'mock', 404);
        $this->authorize_token($order, $download_token);
        abort_unless($order->payment_provider === 'mock', 403);

        $this->confirm_payment($order, $order->payment_reference, 'mock', $analytics);

        return redirect()->route('orders.success', [$order, $download_token]);
    }

    public function mercado_pago_webhook(Request $request, MercadoPagoPaymentGateway $gateway, EventAnalyticsService $analytics): Response
    {
        if (! $gateway->has_valid_webhook_signature($request)) {
            return response(status: 401);
        }

        $payment_id = $gateway->webhook_payment_id($request);

        if ($request->query('type', $request->input('type')) !== 'payment' || $payment_id === null) {
            return response(status: 200);
        }

        // O corpo da notificação não é confiável: o status vem sempre da API.
        $payment = $gateway->find_payment($payment_id);

        if (($payment['status'] ?? null) !== 'approved') {
            return response(status: 200);
        }

        $order = Order::query()->where('public_id', (string) ($payment['external_reference'] ?? ''))->first();

        if (! $order || ! $gateway->payment_matches_order($payment, $order)) {
            Log::warning('Pagamento Mercado Pago aprovado sem pedido correspondente.', [
                'payment_id' => $payment_id,
                'order_id' => $order?->id,
            ]);

            return response(status: 200);
        }

        $this->confirm_payment($order, (string) $payment['id'], 'mercado_pago', $analytics);

        return response(status: 200);
    }

    // Idempotente: notificações repetidas não reaprovam o pedido nem duplicam métricas.
    private function confirm_payment(Order $order, ?string $payment_reference, string $source, EventAnalyticsService $analytics): void
    {
        $paid_cancelled_order = false;

        $newly_paid_order = DB::transaction(function () use ($order, $payment_reference, $source, $analytics, &$paid_cancelled_order): ?Order {
            $locked_order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked_order->status === 'paid') {
                return null;
            }

            // Pedido cancelado (evento encerrado) pode ter perdido as fotos: não vira pago.
            // O pagamento precisa ser estornado pelo painel do Mercado Pago.
            if ($locked_order->status === 'cancelled') {
                Log::error('Pagamento aprovado para pedido cancelado: estornar pelo painel do Mercado Pago.', [
                    'order_id' => $locked_order->id,
                    'payment_reference' => $payment_reference,
                    'source' => $source,
                ]);
                $paid_cancelled_order = true;

                return null;
            }

            $locked_order->mark_as_paid($payment_reference);

            $analytics->record(
                event: $locked_order->event,
                type: 'paid_order',
                source: $source,
                order: $locked_order,
                metadata: [
                    'total_amount' => (float) $locked_order->total_amount,
                    'items_count' => $locked_order->items()->count(),
                ],
            );

            return $locked_order;
        });

        // Fora da transação e só na primeira confirmação: webhook repetido não reenvia.
        // O pagamento já foi confirmado: falha ao enfileirar o e-mail não pode virar erro 500
        // (o Mercado Pago reenviaria e o pedido, já pago, nunca dispararia o e-mail).
        if ($newly_paid_order) {
            try {
                Mail::to($newly_paid_order->buyer_email)->queue(new OrderPaidMail($newly_paid_order));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($paid_cancelled_order) {
            $this->alert_paid_cancelled_order($order, $payment_reference);
        }
    }

    /**
     * Avisa os administradores por e-mail: o comprador pagou e não vai receber fotos, então
     * o estorno precisa ser feito rápido. O Mercado Pago reenvia a notificação, por isso
     * cada pagamento gera um único alerta.
     */
    private function alert_paid_cancelled_order(Order $order, ?string $payment_reference): void
    {
        try {
            if (! Cache::add("alert:paid-cancelled-order:{$order->id}:{$payment_reference}", true, now()->addDays(30))) {
                return;
            }

            $admin_emails = User::query()->where('role', 'admin')->pluck('email');

            if ($admin_emails->isEmpty()) {
                Log::error('Nenhum administrador para receber o alerta de pagamento de pedido cancelado.', ['order_id' => $order->id]);

                return;
            }

            Mail::to($admin_emails->all())->queue(new PaidCancelledOrderAlertMail($order->fresh(), $payment_reference));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function authorize_token(Order $order, string $download_token): void
    {
        abort_unless(hash_equals((string) $order->download_token, $download_token), 403);
    }
}

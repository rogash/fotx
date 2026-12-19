<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PaidCancelledOrderAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public ?string $payment_reference) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[Fotx] Estornar pagamento: pedido {$this->order->public_id} estava cancelado",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.alerts.paid-cancelled-order',
            with: [
                'event_name' => $this->order->event->name,
                'public_id' => $this->order->public_id,
                'payment_reference' => $this->payment_reference ?? 'não informado',
                'total' => 'R$ '.number_format((float) $this->order->total_amount, 2, ',', '.'),
                'order_url' => route('events.orders.show', [$this->order->event, $this->order]),
            ],
        );
    }
}

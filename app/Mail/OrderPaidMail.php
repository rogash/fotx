<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderPaidMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Suas fotos do evento {$this->order->event->name} estão liberadas",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.orders.paid',
            with: [
                'event_name' => $this->order->event->name,
                'public_id' => $this->order->public_id,
                'photos_count' => $this->order->items()->count(),
                'total' => 'R$ '.number_format((float) $this->order->total_amount, 2, ',', '.'),
                'downloads_url' => route('orders.downloads', [$this->order, $this->order->download_token]),
            ],
        );
    }
}

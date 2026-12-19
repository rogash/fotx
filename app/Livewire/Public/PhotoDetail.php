<?php

namespace App\Livewire\Public;

use App\Models\Event;
use App\Models\EventPhoto;
use App\Services\CartService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Livewire\Component;

class PhotoDetail extends Component
{
    public Event $event;

    public EventPhoto $event_photo;

    public function mount(string $slug, EventPhoto $event_photo): void
    {
        $this->event = Event::query()
            ->where('slug', $slug)
            ->where('status', 'published')
            ->firstOrFail();

        abort_if($event_photo->event_id !== $this->event->id || $event_photo->status !== 'ready', 404);

        if (! $this->event->is_unlocked_for_session()) {
            throw new HttpResponseException(redirect()->route('public.events.show', $this->event->slug));
        }

        $this->event_photo = $event_photo;
    }

    public function hydrate(): void
    {
        abort_unless($this->event->status === 'published' && $this->event->is_unlocked_for_session(), 403);
    }

    public function add_to_cart(CartService $cart_service): void
    {
        if (! $cart_service->add_photo($this->event_photo->load('event'))) {
            $this->addError('cart', $cart_service->other_event_message());

            return;
        }

        $this->dispatch('cart-updated');
        session()->flash('status', 'Foto adicionada ao carrinho.');
    }

    public function remove_from_cart(CartService $cart_service): void
    {
        $cart_service->remove_photo($this->event_photo->id);
        $this->dispatch('cart-updated');
        session()->flash('status', 'Foto removida do carrinho.');
    }

    public function render(CartService $cart_service)
    {
        return view('livewire.public.photo-detail', [
            'is_in_cart' => $cart_service->has_photo($this->event_photo->id),
            'cart_count' => $cart_service->count(),
            'next_discount' => $cart_service->next_discount(),
        ])->layout('layouts.public', [
            'title' => "Foto do evento {$this->event->name}",
            'description' => "Foto do evento {$this->event->name} em alta resolução.",
            'og_image' => $this->is_protected() ? null : route('media.photos.watermarked', $this->event_photo),
            'noindex' => $this->is_protected(),
        ]);
    }

    private function is_protected(): bool
    {
        return $this->event->has_minors || $this->event->requires_access_code();
    }
}

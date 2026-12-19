<?php

namespace App\Livewire\Public;

use App\Models\Event;
use App\Services\EventAnalyticsService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EventPage extends Component
{
    public Event $event;

    #[Locked]
    public bool $is_available = false;

    public string $access_code = '';

    public function mount(string $slug): void
    {
        $this->event = Event::query()
            ->where('slug', $slug)
            ->firstOrFail();

        $this->is_available = $this->event->status === 'published';

        if (! $this->is_available) {
            return;
        }

        $analytics = app(EventAnalyticsService::class);
        $analytics->record(
            event: $this->event,
            type: 'event_view',
            source: request()->query('via') === 'qr' ? 'qr' : 'direct',
            metadata: ['path' => request()->path()],
        );

        if (request()->query('via') === 'qr') {
            $analytics->record(
                event: $this->event,
                type: 'qr_view',
                source: 'qr',
                metadata: ['path' => request()->path()],
            );
        }
    }

    public function unlock(): void
    {
        $this->validate(['access_code' => ['required', 'string', 'max:40']]);

        $key = 'event-access:'.$this->event->id.':'.sha1((string) request()->ip());
        // Teto por evento, além do por IP: trocar de IP (IPv6, rede móvel) não dá tentativas infinitas.
        $event_key = 'event-access:'.$this->event->id;

        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($event_key, 50)) {
            $seconds = max(RateLimiter::availableIn($key), RateLimiter::availableIn($event_key));
            $this->addError('access_code', "Muitas tentativas. Tente novamente em {$seconds} segundos.");

            return;
        }

        if (! $this->event->unlock_with($this->access_code)) {
            RateLimiter::hit($key, 10 * 60);
            RateLimiter::hit($event_key, 60 * 60);
            $this->addError('access_code', 'Código incorreto. Confira o código que você recebeu da escola ou do fotógrafo.');

            return;
        }

        RateLimiter::clear($key);
        $this->reset('access_code');
    }

    public function render()
    {
        // Evento com menores ou com código não deve aparecer em buscadores.
        $noindex = $this->event->has_minors || $this->event->requires_access_code();

        if (! $this->is_available) {
            return view('livewire.public.event-unavailable')
                ->layout('layouts.public', ['title' => $this->event->name, 'noindex' => $noindex]);
        }

        if (! $this->event->is_unlocked_for_session()) {
            return view('livewire.public.event-locked')
                ->layout('layouts.public', ['title' => $this->event->name, 'noindex' => true]);
        }

        $photos_count = $this->event->ready_photos()->count();

        return view('livewire.public.event-page', [
            'photos_count' => $photos_count,
            'discount_tiers' => config('fotx.cart_volume_discounts', []),
        ])->layout('layouts.public', [
            'title' => $this->event->name,
            'description' => $this->event->face_search_enabled()
                ? "Encontre suas fotos do evento {$this->event->name} por selfie ou número e baixe em alta resolução."
                : "Encontre suas fotos do evento {$this->event->name} pelo número ou nome e baixe em alta resolução.",
            'og_image' => ! $noindex && $this->event->cover_photo?->is_publicly_served()
                ? route('media.photos.watermarked', $this->event->cover_photo)
                : null,
            'noindex' => $noindex,
        ]);
    }
}

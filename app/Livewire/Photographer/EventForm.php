<?php

namespace App\Livewire\Photographer;

use App\Models\Event;
use App\Services\FaceRecognitionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class EventForm extends Component
{
    public ?Event $event = null;

    public string $name = '';

    public string $slug = '';

    public ?string $event_date = null;

    public ?string $location = null;

    public ?string $description = null;

    public string $price_per_photo = '25.00';

    public string $status = 'draft';

    public bool $public_gallery = false;

    public bool $show_in_catalog = false;

    public bool $has_minors = false;

    public ?string $access_code = null;

    public function mount(?Event $event = null): void
    {
        if ($event?->exists) {
            $this->authorize('update', $event);
            $this->event = $event;
            $this->fill($event->only(['name', 'slug', 'event_date', 'location', 'description', 'price_per_photo', 'status', 'public_gallery', 'show_in_catalog', 'has_minors', 'access_code']));
            $this->event_date = $event->event_date?->format('Y-m-d');
        } else {
            $this->authorize('create', Event::class);
        }
    }

    public function updatedName(): void
    {
        if (! $this->event?->exists || blank($this->slug)) {
            $this->slug = Str::slug($this->name);
        }
    }

    public function updatedHasMinors(): void
    {
        if ($this->has_minors) {
            $this->public_gallery = false;
            $this->show_in_catalog = false;
        }
    }

    public function save(FaceRecognitionService $face_recognition_service): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('events', 'slug')->ignore($this->event?->id)],
            'event_date' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price_per_photo' => ['required', 'numeric', 'min:1', 'max:999999'],
            'status' => ['required', Rule::in($this->event?->closed_at ? ['archived'] : ['draft', 'published', 'archived'])],
            'public_gallery' => ['boolean'],
            'show_in_catalog' => ['boolean'],
            'has_minors' => ['boolean'],
            'access_code' => ['nullable', 'required_if:has_minors,true', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'],
        ], [
            'access_code.required_if' => 'Evento com menores precisa de um código de acesso.',
            'access_code.regex' => 'Use só letras, números e hífen no código de acesso.',
        ]);

        $validated['access_code'] = filled($validated['access_code']) ? Event::normalize_access_code($validated['access_code']) : null;

        // Slug gerado só do nome é fácil de adivinhar; em evento com menores ganha um sufixo aleatório.
        if ($validated['has_minors'] && $validated['slug'] === Str::slug($validated['name'])) {
            $validated['slug'] .= '-'.Str::lower(Str::random(6));
        }

        $was_face_search_enabled = $this->event?->exists ? $this->event->face_search_enabled() : false;

        $event = Event::query()->updateOrCreate(
            ['id' => $this->event?->id],
            [...$validated, 'user_id' => $this->event?->user_id ?? Auth::id()]
        );

        if ($was_face_search_enabled && ! $event->face_search_enabled()) {
            $face_recognition_service->forget_event($event);
        }

        if (! $this->event?->exists) {
            $event->members()->updateOrCreate(
                ['user_id' => Auth::id()],
                ['role' => 'owner'],
            );
        }

        $this->redirectRoute('events.show', $event, navigate: true);
    }

    public function render()
    {
        return view('livewire.photographer.event-form');
    }
}

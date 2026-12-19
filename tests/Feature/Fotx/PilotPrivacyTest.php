<?php

namespace Tests\Feature\Fotx;

use App\Jobs\IndexPhotoFacesJob;
use App\Livewire\Photographer\EventForm;
use App\Livewire\Public\EventPage;
use App\Livewire\Public\SelfieSearch;
use App\Models\Event;
use App\Models\EventAnalytic;
use App\Models\EventPhoto;
use App\Models\Order;
use App\Models\PhotoFace;
use App\Models\User;
use App\Services\PhotoProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class PilotPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_event_with_access_code_shows_only_the_code_form(): void
    {
        $event = $this->protected_event();
        $photo = $this->photo($event);

        $this->get(route('public.events.show', $event->slug))
            ->assertOk()
            ->assertSee('Galeria protegida')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertDontSee('Encontre suas fotos em segundos')
            ->assertDontSee(route('media.photos.watermarked', $photo), false);
    }

    public function test_correct_code_unlocks_and_wrong_code_does_not(): void
    {
        $event = $this->protected_event();

        Livewire::test(EventPage::class, ['slug' => $event->slug])
            ->set('access_code', 'errado')
            ->call('unlock')
            ->assertHasErrors('access_code')
            ->assertSee('Galeria protegida')
            ->set('access_code', ' turma3b-2026 ')
            ->call('unlock')
            ->assertHasNoErrors()
            ->assertDontSee('Galeria protegida');

        $this->assertTrue($event->fresh()->is_unlocked_for_session());
    }

    public function test_changing_the_code_locks_sessions_that_used_the_old_one(): void
    {
        $event = $this->protected_event();
        $event->unlock_with('TURMA3B-2026');

        $event->update(['access_code' => 'NOVO-CODIGO']);

        $this->assertFalse($event->fresh()->is_unlocked_for_session());
    }

    public function test_code_attempts_are_rate_limited(): void
    {
        $event = $this->protected_event();
        $component = Livewire::test(EventPage::class, ['slug' => $event->slug]);

        foreach (range(1, 5) as $attempt) {
            $component->set('access_code', "errado{$attempt}")->call('unlock');
        }

        $component->set('access_code', 'TURMA3B-2026')
            ->call('unlock')
            ->assertHasErrors('access_code')
            ->assertSee('Muitas tentativas');
    }

    public function test_media_follows_the_event_access_rules(): void
    {
        $event = $this->protected_event();
        $photo = $this->photo($event);

        $this->get(route('media.photos.watermarked', $photo))->assertNotFound();
        $this->get(route('media.photos.thumbnail', $photo))->assertNotFound();

        $event->unlock_with('TURMA3B-2026');

        $this->get(route('media.photos.watermarked', $photo))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, noimageindex');
    }

    public function test_media_of_unpublished_event_is_served_only_to_the_team_or_by_signed_link(): void
    {
        $owner = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $owner->id, 'status' => 'archived']);
        $photo = $this->photo($event);

        $this->get(route('media.photos.thumbnail', $photo))->assertNotFound();
        $this->get(URL::temporarySignedRoute('media.photos.thumbnail', now()->addHour(), $photo))->assertOk();
        $this->actingAs($owner)->get(route('media.photos.thumbnail', $photo))->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'photographer']))
            ->get(route('media.photos.thumbnail', $photo))
            ->assertNotFound();
    }

    public function test_search_and_photo_page_require_the_code(): void
    {
        $event = $this->protected_event();
        $photo = $this->photo($event);

        Livewire::test(SelfieSearch::class, ['event' => $event])->assertForbidden();

        $this->get(route('public.photos.show', [$event->slug, $photo]))
            ->assertRedirect(route('public.events.show', $event->slug));
    }

    public function test_event_with_minors_cannot_be_listed_or_open_its_gallery(): void
    {
        $event = Event::factory()->create([
            'status' => 'published',
            'has_minors' => true,
            'access_code' => 'TURMA3B-2026',
            'show_in_catalog' => true,
            'public_gallery' => true,
        ]);

        $this->assertFalse($event->show_in_catalog);
        $this->assertFalse($event->public_gallery);
        $this->assertSame(0, Event::query()->inCatalog()->count());
        $this->assertFalse($event->face_search_enabled());
    }

    public function test_event_with_access_code_stays_out_of_the_catalog(): void
    {
        Event::factory()->create(['status' => 'published', 'show_in_catalog' => true, 'access_code' => 'SEGREDO']);

        $this->assertSame(0, Event::query()->inCatalog()->count());
    }

    public function test_event_form_requires_code_for_minors_and_randomizes_slug(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);

        Livewire::actingAs($photographer)
            ->test(EventForm::class)
            ->set('name', 'Fotos da Turma 3B')
            ->set('price_per_photo', '15.00')
            ->set('has_minors', true)
            ->call('save')
            ->assertHasErrors(['access_code' => 'required_if']);

        Livewire::actingAs($photographer)
            ->test(EventForm::class)
            ->set('name', 'Fotos da Turma 3B')
            ->set('price_per_photo', '15.00')
            ->set('has_minors', true)
            ->set('access_code', 'turma3b-2026')
            ->call('save')
            ->assertHasNoErrors();

        $event = Event::query()->sole();
        $this->assertSame('TURMA3B-2026', $event->access_code);
        $this->assertMatchesRegularExpression('/^fotos-da-turma-3b-[a-z0-9]{6}$/', $event->slug);
    }

    public function test_turning_minors_on_forgets_indexed_faces(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $photo = $this->photo($event);
        PhotoFace::query()->create(['event_id' => $event->id, 'event_photo_id' => $photo->id, 'provider_face_id' => 'mock-face']);

        Livewire::actingAs($photographer)
            ->test(EventForm::class, ['event' => $event->fresh()])
            ->set('has_minors', true)
            ->set('access_code', 'TURMA3B-2026')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, PhotoFace::query()->where('event_id', $event->id)->count());
    }

    public function test_photos_of_event_with_minors_are_not_indexed_and_selfie_search_is_off(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['status' => 'published', 'has_minors' => true, 'access_code' => 'TURMA3B-2026']);
        $photo = EventPhoto::factory()->create([
            'event_id' => $event->id,
            'original_path' => "events/{$event->id}/originals/foto.jpg",
            'mime_type' => 'image/jpeg',
            'status' => 'uploaded',
        ]);
        Storage::disk('local')->put($photo->original_path, UploadedFile::fake()->image('foto.jpg', 800, 600)->getContent());

        $this->assertSame('ready', app(PhotoProcessingService::class)->process($photo)->status);
        Queue::assertNotPushed(IndexPhotoFacesJob::class);

        $event->unlock_with('TURMA3B-2026');

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->assertSet('search_mode', 'text')
            ->assertDontSee('Buscar por selfie')
            ->call('set_search_mode', 'selfie')
            ->assertSet('search_mode', 'text')
            ->set('consent_accepted', true)
            ->call('search')
            ->assertForbidden();
    }

    public function test_text_search_does_not_match_filenames_or_short_terms_and_does_not_store_the_term(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $numbered = $this->photo($event, ['filename' => 'IMG_0001.jpg', 'participant_code' => '3087']);
        $this->photo($event, ['filename' => 'IMG_0002.jpg', 'search_keywords' => 'Ana Souza turma 3B']);

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->set('participant_query', 'IMG')
            ->call('search_by_text')
            ->assertCount('results', 0)
            ->set('participant_query', '30')
            ->call('search_by_text')
            ->assertHasErrors('participant_query')
            ->set('participant_query', '308')
            ->call('search_by_text')
            ->assertCount('results', 0)
            ->set('participant_query', '3087')
            ->call('search_by_text')
            ->assertCount('results', 1)
            ->set('participant_query', 'ana souza')
            ->call('search_by_text')
            ->assertCount('results', 1);

        $this->assertSame($numbered->id, EventPhoto::query()->where('participant_code', '3087')->value('id'));
        $this->assertFalse(EventAnalytic::query()->where('type', 'text_search')->get()->contains(
            fn (EventAnalytic $analytic): bool => array_key_exists('query', (array) $analytic->metadata),
        ));
    }

    public function test_text_search_is_rate_limited(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $component = Livewire::test(SelfieSearch::class, ['event' => $event])->set('participant_query', '3087');

        foreach (range(1, 20) as $attempt) {
            $component->call('search_by_text');
        }

        $component->call('search_by_text')->assertHasErrors('participant_query');
    }

    public function test_customer_dashboard_hides_orders_until_email_is_verified_and_lists_only_catalog_events(): void
    {
        $customer = User::factory()->unverified()->create(['role' => 'customer', 'email' => 'cliente@fotx.test']);
        $order = Order::query()->create([
            'event_id' => Event::factory()->create()->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-1',
        ]);
        Event::factory()->create(['name' => 'Evento Fora da Vitrine', 'status' => 'published', 'show_in_catalog' => false]);

        $this->actingAs($customer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee($order->public_id)
            ->assertDontSee($order->download_token)
            ->assertDontSee('Evento Fora da Vitrine');
    }

    public function test_closed_event_cannot_be_published_again(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'archived', 'closed_at' => now()]);

        Livewire::actingAs($photographer)
            ->test(EventForm::class, ['event' => $event->fresh()])
            ->set('status', 'published')
            ->call('save')
            ->assertHasErrors('status');

        $event->update(['status' => 'published']);
        $this->assertSame('archived', $event->fresh()->status);
    }

    public function test_event_page_availability_cannot_be_forced_by_the_client(): void
    {
        $event = Event::factory()->create(['status' => 'draft']);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(EventPage::class, ['slug' => $event->slug])->set('is_available', true);
    }

    public function test_search_of_unpublished_event_is_forbidden(): void
    {
        $event = Event::factory()->create(['status' => 'archived']);

        Livewire::test(SelfieSearch::class, ['event' => $event])->assertForbidden();
    }

    public function test_event_with_minors_cannot_be_saved_without_code(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Event::factory()->create(['has_minors' => true, 'access_code' => null]);
    }

    private function protected_event(): Event
    {
        return Event::factory()->create(['status' => 'published', 'access_code' => 'TURMA3B-2026']);
    }

    private function photo(Event $event, array $attributes = []): EventPhoto
    {
        $photo = EventPhoto::factory()->create(['event_id' => $event->id, 'status' => 'ready', ...$attributes]);
        $photo->update([
            'thumbnail_path' => "events/{$event->id}/thumbnails/{$photo->public_id}.jpg",
            'watermarked_path' => "events/{$event->id}/watermarked/{$photo->public_id}.jpg",
        ]);
        Storage::disk('local')->put($photo->thumbnail_path, 'miniatura');
        Storage::disk('local')->put($photo->watermarked_path, 'marca');

        return $photo;
    }
}

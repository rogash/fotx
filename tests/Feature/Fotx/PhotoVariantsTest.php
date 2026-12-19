<?php

namespace Tests\Feature\Fotx;

use App\Jobs\IndexPhotoFacesJob;
use App\Livewire\Photographer\EventPhotoUploader;
use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\Order;
use App\Models\User;
use App\Services\PhotoProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhotoVariantsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();
    }

    public function test_photos_with_same_filename_get_their_own_variants(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set('photos', [
                UploadedFile::fake()->image('IMG_0001.jpg', 900, 600),
                UploadedFile::fake()->image('IMG_0001.jpg', 600, 900),
            ])
            ->call('upload_photos');

        $photos = EventPhoto::query()->where('event_id', $event->id)->get();

        $this->assertCount(2, $photos);
        $this->assertSame(['ready', 'ready'], $photos->pluck('status')->all());
        $this->assertCount(2, $photos->pluck('thumbnail_path')->unique());
        $this->assertCount(2, $photos->pluck('watermarked_path')->unique());

        foreach ($photos as $photo) {
            $this->assertSame("events/{$event->id}/thumbnails/{$photo->public_id}.jpg", $photo->thumbnail_path);
            $this->assertSame("events/{$event->id}/watermarked/{$photo->public_id}.jpg", $photo->watermarked_path);
            Storage::disk('local')->assertExists([$photo->thumbnail_path, $photo->watermarked_path]);
        }

        // Cada versão foi gerada da própria foto: retrato e paisagem não podem ter a mesma miniatura.
        $this->assertNotSame(
            Storage::disk('local')->get($photos[0]->thumbnail_path),
            Storage::disk('local')->get($photos[1]->thumbnail_path),
        );
    }

    public function test_deleting_a_photo_keeps_the_variants_of_a_same_named_photo(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $uploader = Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set('photos', [
                UploadedFile::fake()->image('IMG_0001.jpg', 900, 600),
                UploadedFile::fake()->image('IMG_0001.jpg', 600, 900),
            ])
            ->call('upload_photos');
        [$removed, $kept] = EventPhoto::query()->where('event_id', $event->id)->orderBy('id')->get()->all();

        $uploader->call('delete_photo', $removed->id);

        Storage::disk('local')->assertMissing([$removed->thumbnail_path, $removed->watermarked_path]);
        Storage::disk('local')->assertExists([$kept->thumbnail_path, $kept->watermarked_path]);
    }

    public function test_photo_in_an_order_cannot_be_deleted(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $photo = $this->legacy_photo($event, 900, 600);
        Storage::disk('local')->put($photo->watermarked_path, 'vendida');
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-123',
        ]);
        $order->items()->create(['event_photo_id' => $photo->id, 'price' => 20]);

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->call('delete_photo', $photo->id)
            ->assertHasErrors('delete_photo')
            ->assertSee('Esta foto está em um pedido e não pode ser removida.');

        $this->assertModelExists($photo);
        $this->assertSame(1, $order->items()->count());
        Storage::disk('local')->assertExists([$photo->original_path, $photo->watermarked_path]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadable_images(): array
    {
        return [
            'formato sem suporte (antes copiava o original)' => ['image/gif', 'GIF89a'],
            'formato que o GD não abre (antes copiava o original)' => ['image/heic', 'ftypheic'],
            'jpeg corrompido' => ['image/jpeg', 'isto não é um jpeg'],
        ];
    }

    #[DataProvider('unreadable_images')]
    public function test_unreadable_image_fails_instead_of_publishing_the_original(string $mime_type, string $content): void
    {
        $event_photo = EventPhoto::factory()->create([
            'original_path' => 'events/1/originals/original.bin',
            'thumbnail_path' => null,
            'watermarked_path' => null,
            'mime_type' => $mime_type,
            'status' => 'uploaded',
        ]);
        Storage::disk('local')->put($event_photo->original_path, $content);

        $processed = app(PhotoProcessingService::class)->process($event_photo);

        $this->assertSame('failed', $processed->status);
        $this->assertNull($processed->thumbnail_path);
        $this->assertNull($processed->watermarked_path);
        $this->assertSame([], Storage::disk('local')->allFiles("events/{$event_photo->event_id}/thumbnails"));
        $this->assertSame([], Storage::disk('local')->allFiles("events/{$event_photo->event_id}/watermarked"));
        Queue::assertNotPushed(IndexPhotoFacesJob::class);
    }

    public function test_repair_command_regenerates_legacy_variants_and_removes_unused_files(): void
    {
        $event = Event::factory()->create();
        $first = $this->legacy_photo($event, 900, 600);
        $second = $this->legacy_photo($event, 600, 900);
        $current = $this->legacy_photo($event, 800, 800);
        $current->update(app(PhotoProcessingService::class)->build_variants($current));
        Storage::disk('local')->put("events/{$event->id}/thumbnails/IMG_0001.jpg", 'miniatura antiga');
        Storage::disk('local')->put("events/{$event->id}/watermarked/IMG_0001.jpg", 'marca d\'água antiga');

        $this->artisan('fotx:repair-photo-variants', ['--dry-run' => true])
            ->expectsOutputToContain('Fotos com versões no caminho antigo: 2')
            ->assertSuccessful();
        $this->assertSame("events/{$event->id}/thumbnails/IMG_0001.jpg", $first->fresh()->thumbnail_path);

        $this->artisan('fotx:repair-photo-variants', ['event' => $event->slug])
            ->expectsOutputToContain('Fotos regeradas: 2')
            ->expectsOutputToContain('Arquivos antigos removidos: 2')
            ->assertSuccessful();

        foreach ([$first->fresh(), $second->fresh()] as $photo) {
            $this->assertSame("events/{$event->id}/thumbnails/{$photo->public_id}.jpg", $photo->thumbnail_path);
            $this->assertSame("events/{$event->id}/watermarked/{$photo->public_id}.jpg", $photo->watermarked_path);
            Storage::disk('local')->assertExists([$photo->thumbnail_path, $photo->watermarked_path]);
        }
        Storage::disk('local')->assertMissing([
            "events/{$event->id}/thumbnails/IMG_0001.jpg",
            "events/{$event->id}/watermarked/IMG_0001.jpg",
        ]);
        $this->assertSame($current->thumbnail_path, $current->fresh()->thumbnail_path);
        Queue::assertNotPushed(IndexPhotoFacesJob::class);
    }

    public function test_failed_repair_takes_photo_offline_and_keeps_shared_files(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $first = $this->legacy_photo($event, 900, 600);
        $broken = $this->legacy_photo($event, 600, 900);
        $broken->update(['mime_type' => 'image/heic']);
        Storage::disk('local')->put("events/{$event->id}/thumbnails/IMG_0001.jpg", 'cópia antiga');
        Storage::disk('local')->put("events/{$event->id}/watermarked/IMG_0001.jpg", 'cópia antiga');

        $this->artisan('fotx:repair-photo-variants', ['event' => (string) $event->id])
            ->expectsOutputToContain('Fotos regeradas: 1')
            ->expectsOutputToContain('Arquivos antigos removidos: 0')
            ->expectsOutputToContain('tiradas do ar (status failed): 1')
            ->assertFailed();

        $this->assertSame('ready', $first->fresh()->status);
        $this->assertSame('failed', $broken->fresh()->status);
        $this->assertSame("events/{$event->id}/thumbnails/IMG_0001.jpg", $broken->fresh()->thumbnail_path);
        Storage::disk('local')->assertExists("events/{$event->id}/thumbnails/IMG_0001.jpg");
        $this->get(route('media.photos.watermarked', $broken))->assertNotFound();
        $this->get(route('media.photos.thumbnail', $broken))->assertNotFound();
    }

    public function test_repair_command_only_touches_the_given_event(): void
    {
        $event = Event::factory()->create();
        $other_event = Event::factory()->create();
        $this->legacy_photo($event, 900, 600);
        $other_photo = $this->legacy_photo($other_event, 900, 600);
        Storage::disk('local')->put("events/{$other_event->id}/thumbnails/IMG_0001.jpg", 'outro evento');

        $this->artisan('fotx:repair-photo-variants', ['event' => (string) $event->id])
            ->expectsOutputToContain('Fotos regeradas: 1')
            ->assertSuccessful();

        $this->assertSame("events/{$other_event->id}/thumbnails/IMG_0001.jpg", $other_photo->fresh()->thumbnail_path);
        Storage::disk('local')->assertExists("events/{$other_event->id}/thumbnails/IMG_0001.jpg");
    }

    public function test_deleting_a_legacy_photo_keeps_files_still_used_by_a_same_named_photo(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $removed = $this->legacy_photo($event, 900, 600);
        $kept = $this->legacy_photo($event, 600, 900);
        Storage::disk('local')->put($kept->thumbnail_path, 'compartilhada');
        Storage::disk('local')->put($kept->watermarked_path, 'compartilhada');

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->call('delete_photo', $removed->id);

        Storage::disk('local')->assertMissing($removed->original_path);
        Storage::disk('local')->assertExists([$kept->thumbnail_path, $kept->watermarked_path]);
    }

    public function test_reprocessing_a_legacy_photo_removes_its_old_files_when_unused(): void
    {
        $event = Event::factory()->create();
        $photo = $this->legacy_photo($event, 900, 600);
        Storage::disk('local')->put($photo->thumbnail_path, 'antiga');
        Storage::disk('local')->put($photo->watermarked_path, 'antiga');
        $old_paths = [$photo->thumbnail_path, $photo->watermarked_path];

        $processed = app(PhotoProcessingService::class)->process($photo);

        $this->assertSame('ready', $processed->status);
        $this->assertTrue(app(PhotoProcessingService::class)->has_current_variant_paths($processed));
        Storage::disk('local')->assertMissing($old_paths);
        Storage::disk('local')->assertExists([$processed->thumbnail_path, $processed->watermarked_path]);
    }

    public function test_failed_cover_photo_is_not_shown_on_public_pages(): void
    {
        $event = Event::factory()->create(['status' => 'published', 'show_in_catalog' => true]);
        $cover = $this->legacy_photo($event, 900, 600);
        $event->update(['cover_photo_id' => $cover->id]);
        $cover_url = route('media.photos.watermarked', $cover);

        $this->get(route('public.events.show', $event->slug))->assertSee($cover_url, false);

        $cover->update(['status' => 'failed']);

        $this->get(route('public.events.show', $event->slug))->assertDontSee($cover_url, false);
        $this->get(route('public.events.index'))->assertDontSee($cover_url, false);
    }

    public function test_partial_write_removes_the_new_file_and_keeps_the_current_ones(): void
    {
        $event = Event::factory()->create();
        $photo = $this->legacy_photo($event, 900, 600);
        Storage::disk('local')->put($photo->thumbnail_path, 'atual');
        // Um diretório no lugar do arquivo faz a segunda gravação falhar.
        Storage::disk('local')->makeDirectory("events/{$event->id}/watermarked/{$photo->public_id}.jpg");

        $processed = app(PhotoProcessingService::class)->process($photo);

        $this->assertSame('failed', $processed->status);
        $this->assertSame("events/{$event->id}/thumbnails/IMG_0001.jpg", $processed->thumbnail_path);
        Storage::disk('local')->assertMissing("events/{$event->id}/thumbnails/{$photo->public_id}.jpg");
        Storage::disk('local')->assertExists($photo->thumbnail_path);
    }

    public function test_repair_command_rejects_unknown_event(): void
    {
        $this->artisan('fotx:repair-photo-variants', ['event' => 'evento-inexistente'])
            ->expectsOutputToContain('Evento não encontrado')
            ->assertFailed();
    }

    /**
     * Foto processada antes da correção: versões gravadas pelo nome do arquivo enviado.
     */
    private function legacy_photo(Event $event, int $width, int $height): EventPhoto
    {
        $original_path = "events/{$event->id}/originals/".uniqid('original_', true).'.jpg';
        Storage::disk('local')->put($original_path, UploadedFile::fake()->image('IMG_0001.jpg', $width, $height)->getContent());

        return EventPhoto::factory()->create([
            'event_id' => $event->id,
            'original_path' => $original_path,
            'filename' => 'IMG_0001.jpg',
            'thumbnail_path' => "events/{$event->id}/thumbnails/IMG_0001.jpg",
            'watermarked_path' => "events/{$event->id}/watermarked/IMG_0001.jpg",
            'mime_type' => 'image/jpeg',
            'status' => 'ready',
        ]);
    }
}

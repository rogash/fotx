<?php

namespace Tests\Feature\Fotx;

use App\Livewire\Public\Checkout;
use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\FaceSearch;
use App\Models\Order;
use App\Models\PhotoFace;
use App\Models\User;
use App\Services\CartService;
use App\Services\EventClosureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class EventClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_closing_deletes_unsold_photos_faces_and_selfies_and_keeps_sold_photos(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'published']);
        $sold = $this->photo_with_files($event);
        $unsold = $this->photo_with_files($event);
        $event->update(['cover_photo_id' => $unsold->id]);
        $order = $this->paid_order($event, $sold);
        PhotoFace::query()->create(['event_id' => $event->id, 'event_photo_id' => $sold->id, 'provider_face_id' => 'face-1']);
        PhotoFace::query()->create(['event_id' => $event->id, 'event_photo_id' => $unsold->id, 'provider_face_id' => 'face-2']);
        Storage::disk('local')->put("events/{$event->id}/selfies/selfie.jpg", 'selfie');
        $face_search = FaceSearch::query()->create([
            'event_id' => $event->id,
            'selfie_path' => "events/{$event->id}/selfies/selfie.jpg",
            'status' => 'done',
            'consent_accepted' => true,
        ]);

        $this->actingAs($photographer)
            ->post(route('events.close', $event))
            ->assertRedirect(route('events.show', $event))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '1 foto(s) não vendida(s) apagada(s)')
                && str_contains($status, '1 foto(s) mantida(s)'));

        $event->refresh();
        $this->assertSame('archived', $event->status);
        $this->assertNotNull($event->closed_at);
        $this->assertNull($event->cover_photo_id);

        $this->assertModelMissing($unsold);
        Storage::disk('local')->assertMissing([$unsold->original_path, $unsold->thumbnail_path, $unsold->watermarked_path]);

        $this->assertModelExists($sold);
        Storage::disk('local')->assertExists([$sold->original_path, $sold->thumbnail_path, $sold->watermarked_path]);
        $this->assertSame(1, $order->items()->count());
        $this->get(URL::temporarySignedRoute('orders.download', now()->addMinutes(15), [$order, $sold]))->assertOk();

        $this->assertSame(0, PhotoFace::query()->where('event_id', $event->id)->count());
        $this->assertModelMissing($face_search);
        Storage::disk('local')->assertMissing("events/{$event->id}/selfies/selfie.jpg");
    }

    public function test_sold_cover_is_kept(): void
    {
        $event = Event::factory()->create();
        $sold = $this->photo_with_files($event);
        $event->update(['cover_photo_id' => $sold->id]);
        $this->paid_order($event, $sold);

        app(EventClosureService::class)->close($event);

        $this->assertSame($sold->id, $event->fresh()->cover_photo_id);
    }

    public function test_closing_twice_does_not_fail_nor_change_closed_at(): void
    {
        $event = Event::factory()->create();
        $sold = $this->photo_with_files($event);
        $this->photo_with_files($event);
        $this->paid_order($event, $sold);

        $first = app(EventClosureService::class)->close($event);
        $closed_at = $event->fresh()->closed_at;
        $this->travel(1)->days();
        $second = app(EventClosureService::class)->close($event->fresh());

        $this->assertSame(1, $first['photos_deleted']);
        $this->assertSame(0, $second['photos_deleted']);
        $this->assertSame(1, $second['photos_kept']);
        $this->assertTrue($closed_at->equalTo($event->fresh()->closed_at));
        Storage::disk('local')->assertExists($sold->original_path);
    }

    public function test_variant_shared_with_a_sold_photo_is_kept(): void
    {
        $event = Event::factory()->create();
        $sold = $this->photo_with_files($event);
        $unsold = $this->photo_with_files($event);
        $unsold->update(['thumbnail_path' => $sold->thumbnail_path, 'watermarked_path' => $sold->watermarked_path]);
        $this->paid_order($event, $sold);

        app(EventClosureService::class)->close($event);

        $this->assertModelMissing($unsold);
        Storage::disk('local')->assertMissing($unsold->original_path);
        Storage::disk('local')->assertExists([$sold->thumbnail_path, $sold->watermarked_path]);
    }

    public function test_closed_event_cannot_be_published_again(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        app(EventClosureService::class)->close($event);

        $this->actingAs($photographer)->post(route('events.publish', $event));

        $this->assertSame('archived', $event->fresh()->status);
        $this->actingAs($photographer)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Encerrado em '.$event->fresh()->closed_at->format('d/m/Y'))
            ->assertDontSee('Encerrar evento');
    }

    public function test_other_photographer_cannot_close_event(): void
    {
        $owner = User::factory()->create(['role' => 'photographer']);
        $intruder = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $owner->id, 'status' => 'published']);
        $photo = $this->photo_with_files($event);

        $this->actingAs($intruder)->post(route('events.close', $event))->assertForbidden();

        $this->assertSame('published', $event->fresh()->status);
        $this->assertNull($event->fresh()->closed_at);
        $this->assertModelExists($photo);
        Storage::disk('local')->assertExists($photo->original_path);
    }

    private function photo_with_files(Event $event): EventPhoto
    {
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $event_photo->update([
            'original_path' => "events/{$event->id}/originals/{$event_photo->public_id}.jpg",
            'thumbnail_path' => "events/{$event->id}/thumbnails/{$event_photo->public_id}.jpg",
            'watermarked_path' => "events/{$event->id}/watermarked/{$event_photo->public_id}.jpg",
        ]);
        Storage::disk('local')->put($event_photo->original_path, 'original');
        Storage::disk('local')->put($event_photo->thumbnail_path, 'miniatura');
        Storage::disk('local')->put($event_photo->watermarked_path, 'marca');

        return $event_photo;
    }

    private function paid_order(Event $event, EventPhoto $event_photo): Order
    {
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-'.$event_photo->id,
        ]);
        $order->items()->create(['event_photo_id' => $event_photo->id, 'price' => 20]);

        return $order;
    }

    public function test_closing_cancels_abandoned_pending_orders_and_keeps_photos_of_recent_ones(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'published']);
        $abandoned_photo = $this->photo_with_files($event);
        $recent_photo = $this->photo_with_files($event);
        $abandoned = $this->pending_order($event, $abandoned_photo, now()->subDays(5));
        $recent = $this->pending_order($event, $recent_photo, now()->subHour());

        $this->actingAs($photographer)->post(route('events.close', $event))->assertRedirect();

        $this->assertSame('cancelled', $abandoned->fresh()->status);
        $this->assertModelMissing($abandoned_photo);
        $this->assertSame('pending', $recent->fresh()->status);
        $this->assertModelExists($recent_photo);
        Storage::disk('local')->assertExists($recent_photo->original_path);
    }

    public function test_checkout_refuses_photos_of_a_closed_event(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $photo = $this->photo_with_files($event);
        app(CartService::class)->add_photo($photo->load('event'));
        $event->update(['status' => 'archived', 'closed_at' => now()]);

        Livewire::test(Checkout::class)
            ->set('buyer_email', 'cliente@fotx.test')
            ->call('start_payment')
            ->assertHasErrors('payment');

        $this->assertSame(0, Order::query()->count());
    }

    private function pending_order(Event $event, EventPhoto $photo, $created_at): Order
    {
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'pending',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PENDENTE-'.$photo->id,
        ]);
        $order->items()->create(['event_photo_id' => $photo->id, 'price' => 20]);
        $order->forceFill(['created_at' => $created_at])->save();

        return $order;
    }
}

<?php

namespace Tests\Feature\Fotx;

use App\Livewire\Photographer\EventForm;
use App\Livewire\Photographer\EventPhotoUploader;
use App\Livewire\Public\Checkout;
use App\Livewire\Public\SelfieSearch;
use App\Mail\OrderPaidMail;
use App\Mail\PaidCancelledOrderAlertMail;
use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\FaceSearch;
use App\Models\Order;
use App\Models\PhotoBatch;
use App\Models\User;
use App\Services\CartService;
use App\Services\Payments\MercadoPagoPaymentGateway;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class FotxMvpTest extends TestCase
{
    use RefreshDatabase;

    public function test_photographer_creates_event(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);

        Livewire::actingAs($photographer)
            ->test(EventForm::class)
            ->set('name', 'Corrida Fotx')
            ->set('slug', 'corrida-fotx')
            ->set('price_per_photo', '19.90')
            ->set('status', 'published')
            ->call('save');

        $this->assertDatabaseHas('events', [
            'name' => 'Corrida Fotx',
            'slug' => 'corrida-fotx',
            'user_id' => $photographer->id,
        ]);
    }

    public function test_customer_dashboard_does_not_show_photographer_actions(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Minhas fotos')
            ->assertSee('Área do cliente')
            ->assertDontSee('Novo evento')
            ->assertDontSee('Fotos enviadas');
    }

    public function test_customer_cannot_access_photographer_events_area(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->get(route('events.index'))
            ->assertForbidden();
    }

    public function test_photo_upload_creates_record(): void
    {
        Storage::fake('local');

        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set('photos', [UploadedFile::fake()->image('foto.jpg', 900, 600)->size(600)])
            ->call('upload_photos');

        $this->assertDatabaseHas('event_photos', [
            'event_id' => $event->id,
            'uploaded_by' => $photographer->id,
            'photographer_id' => $photographer->id,
            'filename' => 'foto.jpg',
        ]);

        $this->assertDatabaseHas('photo_batches', [
            'event_id' => $event->id,
            'uploaded_by' => $photographer->id,
            'total_files' => 1,
        ]);
    }

    public function test_public_event_opens(): void
    {
        $event = Event::factory()->create(['status' => 'published']);

        $this->get(route('public.events.show', $event->slug))
            ->assertOk()
            ->assertSee('Encontre suas fotos em segundos')
            ->assertSee('Falar no WhatsApp');

        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'type' => 'event_view',
            'source' => 'direct',
        ]);
    }

    public function test_public_event_opened_from_qr_records_qr_metrics(): void
    {
        $event = Event::factory()->create(['status' => 'published']);

        $this->get(route('public.events.show', [$event->slug, 'via' => 'qr']))
            ->assertOk();

        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'type' => 'event_view',
            'source' => 'qr',
        ]);

        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'type' => 'qr_view',
            'source' => 'qr',
        ]);
    }

    public function test_unpublished_public_event_shows_friendly_unavailable_page(): void
    {
        $event = Event::factory()->create(['status' => 'draft']);

        $this->get(route('public.events.show', $event->slug))
            ->assertOk()
            ->assertSee('Evento indisponível')
            ->assertSee('Esta galeria ainda não está publicada.');

        $this->assertDatabaseMissing('event_analytics', [
            'event_id' => $event->id,
            'type' => 'event_view',
        ]);
    }

    public function test_selfie_search_creates_face_search(): void
    {
        Storage::fake('local');

        $event = Event::factory()->create(['status' => 'published']);
        EventPhoto::factory()->count(3)->create(['event_id' => $event->id, 'status' => 'ready']);

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->set('selfie', UploadedFile::fake()->image('selfie.jpg', 600, 600)->size(500))
            ->set('consent_accepted', true)
            ->call('search')
            ->assertSet('consent_accepted', true);

        $this->assertDatabaseHas('face_searches', [
            'event_id' => $event->id,
            'status' => 'done',
            'consent_accepted' => true,
        ]);

        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'type' => 'selfie_search',
            'source' => 'public_event',
        ]);

        $this->assertNotNull(FaceSearch::query()->where('event_id', $event->id)->value('expires_at'));
    }

    public function test_face_search_rate_limit_blocks_repeated_searches(): void
    {
        Storage::fake('local');
        config(['fotx.face_search_max_attempts' => 1]);

        $event = Event::factory()->create(['status' => 'published']);
        EventPhoto::factory()->count(3)->create(['event_id' => $event->id, 'status' => 'ready']);

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->set('selfie', UploadedFile::fake()->image('selfie-1.jpg', 600, 600)->size(500))
            ->set('consent_accepted', true)
            ->call('search')
            ->set('selfie', UploadedFile::fake()->image('selfie-2.jpg', 600, 600)->size(500))
            ->call('search')
            ->assertHasErrors('selfie');

        $this->assertSame(1, FaceSearch::query()->where('event_id', $event->id)->count());
    }

    public function test_expired_selfie_purge_removes_files_and_rows(): void
    {
        Storage::fake('local');

        $event = Event::factory()->create();
        Storage::disk('local')->put('events/1/selfies/expired.jpg', 'selfie');
        $face_search = FaceSearch::query()->create([
            'event_id' => $event->id,
            'selfie_path' => 'events/1/selfies/expired.jpg',
            'status' => 'done',
            'consent_accepted' => true,
            'expires_at' => now()->subMinute(),
        ]);

        Artisan::call('fotx:purge-expired-selfies');

        Storage::disk('local')->assertMissing('events/1/selfies/expired.jpg');
        $this->assertDatabaseMissing('face_searches', ['id' => $face_search->id]);
    }

    public function test_selfie_purge_runs_hourly_and_removes_what_expires_before_next_run(): void
    {
        Storage::fake('local');

        $event = Event::factory()->create();
        $expires_before_next_run = FaceSearch::query()->create([
            'event_id' => $event->id,
            'selfie_path' => 'events/1/selfies/vence-em-breve.jpg',
            'status' => 'done',
            'consent_accepted' => true,
            'expires_at' => now()->addMinutes(30),
        ]);
        $expires_later = FaceSearch::query()->create([
            'event_id' => $event->id,
            'selfie_path' => 'events/1/selfies/vence-depois.jpg',
            'status' => 'done',
            'consent_accepted' => true,
            'expires_at' => now()->addHours(2),
        ]);

        Artisan::call('fotx:purge-expired-selfies');

        $this->assertDatabaseMissing('face_searches', ['id' => $expires_before_next_run->id]);
        $this->assertDatabaseHas('face_searches', ['id' => $expires_later->id]);

        Artisan::call('schedule:list');
        $this->assertMatchesRegularExpression('/0 \* \* \* \*\s+php artisan fotx:purge-expired-selfies/', Artisan::output());
    }

    public function test_selfie_search_promises_the_configured_retention(): void
    {
        config(['fotx.face_selfie_ttl_hours' => 24]);
        $event = Event::factory()->create(['status' => 'published']);

        Livewire::test(SelfieSearch::class, ['event' => $event])->assertSee('apagada em até 24 horas');
    }

    public function test_checkout_creates_pending_order(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);

        app(CartService::class)->add_photo($event_photo->load('event'));

        Livewire::test(Checkout::class)
            ->set('buyer_name', 'Cliente Fotx')
            ->set('buyer_email', 'cliente@fotx.test')
            ->call('start_payment');

        $this->assertDatabaseHas('orders', [
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'status' => 'pending',
            'payment_provider' => 'mock',
        ]);

        $order = Order::query()->where('buyer_email', 'cliente@fotx.test')->firstOrFail();

        $this->assertNotNull($order->public_id);
        $this->assertNotNull($order->download_token);
        $this->assertNotNull($order->payment_reference);
        $this->assertNotNull($order->payment_checkout_url);
    }

    public function test_mock_payment_approval_marks_order_as_paid(): void
    {
        $event = Event::factory()->create();
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'pending',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-123',
        ]);

        $this->post(route('payments.mock.approve', [$order, $order->download_token]))
            ->assertRedirect(route('orders.success', [$order, $order->download_token]));

        $this->assertSame('paid', $order->refresh()->status);
        $this->assertNotNull($order->paid_at);
        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'order_id' => $order->id,
            'type' => 'paid_order',
            'source' => 'mock',
        ]);
    }

    public function test_mock_payment_approval_is_unavailable_in_production(): void
    {
        $event = Event::factory()->create();
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'pending',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-PREF-123',
        ]);

        app()->detectEnvironment(fn (): string => 'production');

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->post(route('payments.mock.approve', [$order, $order->download_token]))
            ->assertNotFound();

        $this->assertSame('pending', $order->refresh()->status);
    }

    public function test_checkout_does_not_use_mock_gateway_in_production(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        app(CartService::class)->add_photo(EventPhoto::factory()->create(['event_id' => $event->id])->load('event'));

        app()->detectEnvironment(fn (): string => 'production');

        Livewire::test(Checkout::class)
            ->set('buyer_email', 'cliente@fotx.test')
            ->call('start_payment')
            ->assertHasErrors('payment');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_mercado_pago_checkout_charges_discounted_total_as_single_item(): void
    {
        $this->configure_mercado_pago();
        Http::fake([
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-123', 'init_point' => 'https://mercadopago.test/checkout']),
        ]);

        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        EventPhoto::factory()->count(3)->create(['event_id' => $event->id])
            ->each(fn (EventPhoto $event_photo) => app(CartService::class)->add_photo($event_photo->load('event')));

        Livewire::test(Checkout::class)
            ->set('buyer_email', 'mp@fotx.test')
            ->call('start_payment');

        $order = Order::query()->where('buyer_email', 'mp@fotx.test')->firstOrFail();

        $this->assertSame('mercado_pago', $order->payment_provider);
        $this->assertSame('PREF-123', $order->payment_reference);
        Http::assertSent(fn ($request): bool => count($request['items']) === 1
            && $request['items'][0]['quantity'] === 1
            && $request['items'][0]['unit_price'] === 63.75
            && $request['external_reference'] === $order->public_id);
    }

    public function test_mercado_pago_preference_expires_and_excludes_boleto(): void
    {
        $this->travelTo(now()->setDateTime(2026, 12, 20, 10, 0, 0));
        config(['fotx.payment_expiration_hours' => 24]);
        $this->configure_mercado_pago();
        Http::fake([
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-123', 'init_point' => 'https://mercadopago.test/checkout']),
        ]);
        $order = $this->create_mercado_pago_order(20);

        app(MercadoPagoPaymentGateway::class)->create_checkout($order);

        $expected_expiration = now()->addDay()->format('Y-m-d\TH:i:s.vP');
        Http::assertSent(fn ($request): bool => $request['expires'] === true
            && $request['expiration_date_to'] === $expected_expiration
            && $request['date_of_expiration'] === $expected_expiration
            && $request['payment_methods']['excluded_payment_types'] === [['id' => 'ticket']]);
    }

    public function test_mercado_pago_webhook_does_not_pay_a_cancelled_order(): void
    {
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $order->update(['status' => 'cancelled']);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75]);
        Log::spy();

        $this->send_mercado_pago_webhook('987654')->assertOk();

        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertNull($order->paid_at);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'estornar pelo painel'))->once();
    }

    public function test_paid_cancelled_order_alerts_admins_once_per_payment(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@fotx.test']);
        User::factory()->create(['role' => 'photographer', 'email' => 'fotografo@fotx.test']);
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $order->update(['status' => 'cancelled']);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75]);

        $this->send_mercado_pago_webhook('987654')->assertOk();
        $this->send_mercado_pago_webhook('987654')->assertOk();

        Mail::assertQueued(PaidCancelledOrderAlertMail::class, 1);
        Mail::assertQueued(PaidCancelledOrderAlertMail::class, fn (PaidCancelledOrderAlertMail $mail): bool => $mail->hasTo($admin->email)
            && ! $mail->hasTo('fotografo@fotx.test')
            && $mail->payment_reference === '987654'
            && $mail->order->is($order));
        Mail::assertNotQueued(OrderPaidMail::class);

        $rendered = (new PaidCancelledOrderAlertMail($order->fresh(), '987654'))->render();
        $this->assertStringContainsString((string) $order->public_id, $rendered);
        $this->assertStringContainsString('987654', $rendered);
    }

    public function test_paid_cancelled_order_without_admins_only_logs(): void
    {
        Mail::fake();
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $order->update(['status' => 'cancelled']);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75]);
        Log::spy();

        $this->send_mercado_pago_webhook('987654')->assertOk();

        Mail::assertNothingQueued();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Nenhum administrador'))->once();
    }

    public function test_checkout_keeps_cart_and_creates_no_order_when_gateway_fails(): void
    {
        $this->configure_mercado_pago();
        Http::fake([
            'api.mercadopago.com/checkout/preferences' => Http::response(['message' => 'erro'], 500),
        ]);

        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        app(CartService::class)->add_photo(EventPhoto::factory()->create(['event_id' => $event->id])->load('event'));

        Livewire::test(Checkout::class)
            ->set('buyer_email', 'falha@fotx.test')
            ->call('start_payment')
            ->assertHasErrors('payment');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertSame(1, app(CartService::class)->count());
    }

    public function test_mercado_pago_webhook_marks_order_as_paid_once(): void
    {
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75]);

        $this->send_mercado_pago_webhook('987654')->assertOk();
        $this->send_mercado_pago_webhook('987654')->assertOk();

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame('987654', $order->payment_reference);
        $this->assertNotNull($order->paid_at);
        $this->assertDatabaseCount('event_analytics', 1);
        $this->assertDatabaseHas('event_analytics', [
            'order_id' => $order->id,
            'type' => 'paid_order',
            'source' => 'mercado_pago',
        ]);
    }

    public function test_mercado_pago_webhook_rejects_invalid_signature(): void
    {
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75]);

        $this->send_mercado_pago_webhook('987654', secret: 'segredo-errado')->assertUnauthorized();

        $this->assertSame('pending', $order->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_mercado_pago_webhook_ignores_amount_divergent_from_order(): void
    {
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 1.00]);

        $this->send_mercado_pago_webhook('987654')->assertOk();

        $this->assertSame('pending', $order->refresh()->status);
    }

    public function test_mercado_pago_webhook_keeps_order_pending_when_payment_not_approved(): void
    {
        $this->configure_mercado_pago();
        $order = $this->create_mercado_pago_order(63.75);
        $this->fake_mercado_pago_payment($order, ['transaction_amount' => 63.75, 'status' => 'rejected']);

        $this->send_mercado_pago_webhook('987654')->assertOk();

        $this->assertSame('pending', $order->refresh()->status);
    }

    public function test_public_results_can_add_and_remove_photo_from_cart(): void
    {
        $event = Event::factory()->create();
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->call('add_to_cart', $event_photo->public_id)
            ->call('remove_from_cart', $event_photo->public_id);

        $this->assertSame(0, app(CartService::class)->count());
    }

    public function test_photographer_can_save_photo_search_metadata(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set("metadata.{$event_photo->id}.participant_code", '3087')
            ->set("metadata.{$event_photo->id}.search_keywords", 'Ana Silva Equipe Fotx')
            ->call('save_metadata', $event_photo->id);

        $this->assertDatabaseHas('event_photos', [
            'id' => $event_photo->id,
            'participant_code' => '3087',
            'search_keywords' => 'Ana Silva Equipe Fotx',
        ]);
    }

    public function test_photographer_can_import_photo_search_metadata_csv(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create([
            'event_id' => $event->id,
            'filename' => 'IMG_1001.jpg',
        ]);

        $csv = UploadedFile::fake()->createWithContent(
            'metadados.csv',
            "foto;numero;nome;equipe\nIMG_1001.jpg;3087;Ana Silva;Equipe Fotx\nnao-existe.jpg;9999;Linha Ignorada;Equipe X\n"
        );

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set('metadata_csv', $csv)
            ->call('import_metadata_csv')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('event_photos', [
            'id' => $event_photo->id,
            'participant_code' => '3087',
            'search_keywords' => 'Ana Silva Equipe Fotx',
        ]);
    }

    public function test_public_text_search_finds_photo_by_participant_code(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        EventPhoto::factory()->create([
            'event_id' => $event->id,
            'participant_code' => '3087',
            'search_keywords' => 'Ana Silva Equipe Fotx',
        ]);

        Livewire::test(SelfieSearch::class, ['event' => $event])
            ->set('participant_query', '3087')
            ->call('search_by_text')
            ->assertSet('has_searched', true)
            ->assertSet('result_source', 'text')
            ->assertSee('Nº 3087')
            ->assertDontSee('compatível');

        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'type' => 'text_search',
            'source' => 'public_event',
        ]);
    }

    public function test_cart_applies_volume_discount(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        EventPhoto::factory()->count(3)->create(['event_id' => $event->id])
            ->each(fn (EventPhoto $event_photo) => app(CartService::class)->add_photo($event_photo->load('event')));

        $summary = app(CartService::class)->summary();

        $this->assertSame(75.0, $summary['subtotal']);
        $this->assertSame(0.15, $summary['discount_percent']);
        $this->assertSame(11.25, $summary['discount_amount']);
        $this->assertSame(63.75, $summary['total']);
    }

    public function test_cart_points_to_next_volume_discount(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        $cart_service = app(CartService::class);
        $photos = EventPhoto::factory()->count(8)->create(['event_id' => $event->id]);

        $photos->take(2)->each(fn (EventPhoto $event_photo) => $cart_service->add_photo($event_photo->load('event')));
        $this->assertSame(['missing_photos' => 1, 'percent' => 0.15], $cart_service->next_discount());

        $photos->slice(2)->each(fn (EventPhoto $event_photo) => $cart_service->add_photo($event_photo->load('event')));
        $this->assertNull($cart_service->next_discount());
    }

    public function test_cart_route_redirects_to_checkout(): void
    {
        $this->get(route('cart.show'))->assertRedirect('/checkout');
    }

    public function test_checkout_removes_photo_from_cart(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        app(CartService::class)->add_photo($event_photo->load('event'));

        Livewire::test(Checkout::class)
            ->assertSee('Suas fotos')
            ->call('remove_photo', $event_photo->public_id)
            ->assertDispatched('cart-updated')
            ->assertSee('Seu carrinho está vazio');

        $this->assertSame(0, app(CartService::class)->count());
    }

    public function test_public_gallery_is_shown_only_when_enabled(): void
    {
        $event = Event::factory()->create(['status' => 'published', 'public_gallery' => false]);
        EventPhoto::factory()->count(2)->create(['event_id' => $event->id, 'status' => 'ready']);

        Livewire::test(SelfieSearch::class, ['event' => $event])->assertDontSee('Todas as fotos');

        $event->update(['public_gallery' => true]);

        Livewire::test(SelfieSearch::class, ['event' => $event->refresh()])
            ->assertSee('Todas as fotos')
            ->assertSee('2 fotos neste evento');
    }

    public function test_photographer_can_enable_public_gallery(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);

        Livewire::actingAs($photographer)
            ->test(EventForm::class)
            ->set('name', 'Corrida Aberta')
            ->set('slug', 'corrida-aberta')
            ->set('price_per_photo', '19.90')
            ->set('public_gallery', true)
            ->call('save');

        $this->assertDatabaseHas('events', ['slug' => 'corrida-aberta', 'public_gallery' => true]);
    }

    public function test_pending_page_links_downloads_when_order_is_paid(): void
    {
        $event = Event::factory()->create();
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
            'payment_provider' => 'mock',
        ]);

        $this->get(route('orders.pending', [$order, $order->download_token]))
            ->assertOk()
            ->assertSee('Suas fotos estão liberadas')
            ->assertSee(route('orders.downloads', [$order, $order->download_token]))
            ->assertSee('Guarde este link');
    }

    public function test_checkout_creates_order_with_discounted_total(): void
    {
        $event = Event::factory()->create(['price_per_photo' => 25.00]);
        EventPhoto::factory()->count(3)->create(['event_id' => $event->id])
            ->each(fn (EventPhoto $event_photo) => app(CartService::class)->add_photo($event_photo->load('event')));

        Livewire::test(Checkout::class)
            ->set('buyer_email', 'desconto@fotx.test')
            ->call('start_payment');

        $this->assertDatabaseHas('orders', [
            'buyer_email' => 'desconto@fotx.test',
            'total_amount' => 63.75,
            'status' => 'pending',
        ]);
    }

    public function test_public_photo_detail_opens(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $event_photo = EventPhoto::factory()->create([
            'event_id' => $event->id,
            'participant_code' => '3087',
        ]);

        $this->get(route('public.photos.show', [$event->slug, $event_photo]))
            ->assertOk()
            ->assertSee('Foto do evento')
            ->assertSee('3087')
            ->assertSee('Adicionar ao carrinho')
            ->assertSee('Compartilhar no WhatsApp');
    }

    public function test_whatsapp_tracking_redirects_and_records_click(): void
    {
        $event = Event::factory()->create(['status' => 'published']);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);

        $response = $this->get(route('tracking.events.whatsapp', [$event->slug, 'photo' => $event_photo->public_id]))
            ->assertRedirect();

        $this->assertStringStartsWith('https://wa.me/', $response->headers->get('Location'));
        $this->assertDatabaseHas('event_analytics', [
            'event_id' => $event->id,
            'event_photo_id' => $event_photo->id,
            'type' => 'whatsapp_click',
            'source' => 'photo',
        ]);
    }

    public function test_download_blocks_photo_not_purchased(): void
    {
        $event = Event::factory()->create();
        $purchased_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $blocked_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
        ]);
        $order->items()->create(['event_photo_id' => $purchased_photo->id, 'price' => 20]);

        $download_url = URL::temporarySignedRoute('orders.download', now()->addMinutes(15), [$order, $blocked_photo]);

        $this->get($download_url)->assertForbidden();
    }

    public function test_download_blocks_unsigned_url(): void
    {
        $event = Event::factory()->create();
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'paid',
        ]);
        $order->items()->create(['event_photo_id' => $event_photo->id, 'price' => 20]);

        $this->get(route('orders.download', [$order, $event_photo]))->assertForbidden();
    }

    public function test_photographer_can_set_cover_photo(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id, 'status' => 'ready']);

        Livewire::actingAs($photographer)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->call('set_cover', $event_photo->id);

        $this->assertSame($event_photo->id, $event->refresh()->cover_photo_id);
    }

    public function test_photographer_can_view_event_orders(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_name' => 'Cliente Pedido',
            'buyer_email' => 'comprador@fotx.test',
            'total_amount' => 35,
            'status' => 'paid',
        ]);
        $order->items()->create(['event_photo_id' => $event_photo->id, 'price' => 35]);

        $this->actingAs($photographer)
            ->get(route('events.orders', $event))
            ->assertOk()
            ->assertSee('comprador@fotx.test')
            ->assertSee('R$ 35,00');
    }

    public function test_photographer_can_view_order_detail(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id, 'filename' => 'vendida.jpg']);
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_name' => 'Cliente Detalhe',
            'buyer_email' => 'detalhe@fotx.test',
            'total_amount' => 42,
            'status' => 'paid',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-123',
        ]);
        $order->items()->create(['event_photo_id' => $event_photo->id, 'price' => 42]);

        $this->actingAs($photographer)
            ->get(route('events.orders.show', [$event, $order]))
            ->assertOk()
            ->assertSee('Cliente Detalhe')
            ->assertSee('vendida.jpg')
            ->assertSee('MOCK-123')
            ->assertSee(route('orders.downloads', [$order, $order->download_token]));
    }

    public function test_photographer_can_export_event_orders_csv(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create(['event_id' => $event->id]);
        $order = Order::query()->create([
            'event_id' => $event->id,
            'buyer_name' => 'Cliente CSV',
            'buyer_email' => 'csv@fotx.test',
            'total_amount' => 58,
            'status' => 'paid',
        ]);
        $order->items()->create(['event_photo_id' => $event_photo->id, 'price' => 58]);

        $response = $this->actingAs($photographer)
            ->get(route('events.orders.export', $event))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();

        $this->assertStringContainsString('pedido_id', $content);
        $this->assertStringContainsString('csv@fotx.test', $content);
        $this->assertStringContainsString('58.00', $content);
    }

    public function test_event_show_has_copyable_public_link(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);

        $this->actingAs($photographer)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Copiar link público')
            ->assertSee('Baixar QR Code')
            ->assertSee('Abrir cartaz')
            ->assertSee('Métricas do evento')
            ->assertSee($event->public_url());
    }

    public function test_photographer_can_archive_event(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'published']);

        $this->actingAs($photographer)
            ->post(route('events.archive', $event))
            ->assertRedirect(route('events.show', $event));

        $this->assertSame('archived', $event->refresh()->status);
    }

    public function test_photographer_can_delete_event_without_orders(): void
    {
        Storage::fake('local');

        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        $event_photo = EventPhoto::factory()->create([
            'event_id' => $event->id,
            'original_path' => 'events/99/originals/photo.jpg',
            'thumbnail_path' => 'events/99/thumbnails/photo.jpg',
            'watermarked_path' => 'events/99/watermarked/photo.jpg',
        ]);
        Storage::disk('local')->put($event_photo->original_path, 'original');
        Storage::disk('local')->put($event_photo->thumbnail_path, 'thumbnail');
        Storage::disk('local')->put($event_photo->watermarked_path, 'watermarked');

        $this->actingAs($photographer)
            ->delete(route('events.destroy', $event))
            ->assertRedirect(route('events.index'));

        $this->assertDatabaseMissing('events', ['id' => $event->id]);
        Storage::disk('local')->assertMissing($event_photo->original_path);
        Storage::disk('local')->assertMissing($event_photo->thumbnail_path);
        Storage::disk('local')->assertMissing($event_photo->watermarked_path);
    }

    public function test_event_with_orders_cannot_be_deleted(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id]);
        Order::query()->create([
            'event_id' => $event->id,
            'buyer_email' => 'cliente@fotx.test',
            'total_amount' => 20,
            'status' => 'pending',
        ]);

        $this->actingAs($photographer)
            ->delete(route('events.destroy', $event))
            ->assertForbidden();

        $this->assertDatabaseHas('events', ['id' => $event->id]);
    }

    public function test_event_owner_can_add_photographer_member(): void
    {
        $owner = User::factory()->create(['role' => 'photographer']);
        $member = User::factory()->create(['role' => 'photographer', 'email' => 'segundo@fotx.test']);
        $event = Event::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($owner)
            ->post(route('events.members.store', $event), [
                'email' => $member->email,
                'role' => 'photographer',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('event_members', [
            'event_id' => $event->id,
            'user_id' => $member->id,
            'role' => 'photographer',
        ]);

        $this->actingAs($member)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee($event->name);
    }

    public function test_event_photographer_member_can_upload_batch(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create(['role' => 'photographer']);
        $member = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $event->members()->create(['user_id' => $member->id, 'role' => 'photographer']);

        Livewire::actingAs($member)
            ->test(EventPhotoUploader::class, ['event' => $event])
            ->set('photos', [UploadedFile::fake()->image('colaborador.jpg', 900, 600)->size(600)])
            ->call('upload_photos');

        $batch = PhotoBatch::query()->where('event_id', $event->id)->firstOrFail();

        $this->assertSame($member->id, $batch->uploaded_by);
        $this->assertDatabaseHas('event_photos', [
            'event_id' => $event->id,
            'photo_batch_id' => $batch->id,
            'uploaded_by' => $member->id,
            'photographer_id' => $member->id,
            'filename' => 'colaborador.jpg',
        ]);
    }

    public function test_photographer_can_view_and_download_event_qr_code(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'published']);

        $this->actingAs($photographer)
            ->get(route('events.qr-code', $event))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml; charset=UTF-8')
            ->assertSee('<svg', false);

        $this->actingAs($photographer)
            ->get(route('events.qr-code', [$event, 'download' => 1]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="fotx-qr-'.$event->slug.'.svg"');
    }

    public function test_photographer_can_open_event_poster(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer']);
        $event = Event::factory()->create(['user_id' => $photographer->id, 'status' => 'published']);

        $this->actingAs($photographer)
            ->get(route('events.poster', $event))
            ->assertOk()
            ->assertSee('Encontre suas fotos deste evento.')
            ->assertSee($event->public_url())
            ->assertSee(route('events.qr-code', $event));
    }

    private function configure_mercado_pago(): void
    {
        config([
            'fotx.payment_gateway' => 'mercado_pago',
            'fotx.mercado_pago_access_token' => 'token-teste',
            'fotx.mercado_pago_webhook_secret' => 'segredo-teste',
        ]);
    }

    private function create_mercado_pago_order(float $total_amount): Order
    {
        return Order::query()->create([
            'event_id' => Event::factory()->create()->id,
            'buyer_email' => 'mp@fotx.test',
            'total_amount' => $total_amount,
            'status' => 'pending',
            'payment_provider' => 'mercado_pago',
            'payment_reference' => 'PREF-123',
        ]);
    }

    private function fake_mercado_pago_payment(Order $order, array $overrides): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/*' => Http::response([
                'id' => 987654,
                'status' => 'approved',
                'currency_id' => 'BRL',
                'external_reference' => $order->public_id,
                ...$overrides,
            ]),
        ]);
    }

    private function send_mercado_pago_webhook(string $payment_id, string $secret = 'segredo-teste'): TestResponse
    {
        $timestamp = '1742505638683';
        $request_id = 'req-'.$payment_id;
        $hash = hash_hmac('sha256', "id:{$payment_id};request-id:{$request_id};ts:{$timestamp};", $secret);

        return $this->postJson(
            route('payments.mercado-pago.webhook').'?data.id='.$payment_id.'&type=payment',
            ['type' => 'payment', 'data' => ['id' => $payment_id]],
            ['x-signature' => "ts={$timestamp},v1={$hash}", 'x-request-id' => $request_id],
        );
    }
}

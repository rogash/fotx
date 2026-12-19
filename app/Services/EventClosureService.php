<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\FaceSearch;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Encerra o evento ao fim da janela de vendas: tira do ar e apaga o que não é
 * mais necessário (fotos não vendidas, rostos e selfies). Pedidos e fotos
 * vendidas ficam: o comprador continua baixando e os registros servem ao fiscal.
 *
 * Cada lote apaga primeiro os registros (um único DELETE, atômico) e só depois
 * os arquivos: se algo falhar no meio, sobra no máximo arquivo órfão, nunca
 * registro apontando para arquivo apagado. Uma transação longa sobre o evento
 * inteiro seguraria locks sem ganho, já que rodar de novo continua de onde parou.
 */
class EventClosureService
{
    private const CHUNK_SIZE = 200;

    // Pedido pendente dentro do prazo de pagamento (mais uma margem) ainda pode ser pago: as fotos dele ficam.
    private const PENDING_ORDER_MARGIN_HOURS = 24;

    public function __construct(
        private FaceRecognitionService $face_recognition_service,
        private PhotoProcessingService $photo_processing_service,
    ) {}

    /**
     * @return array{photos_deleted: int, photos_kept: int, searches_deleted: int, files_deleted: int}
     */
    public function close(Event $event): array
    {
        $this->take_offline($event);
        $pending_cutoff = now()->subHours(config('fotx.payment_expiration_hours', 24) + self::PENDING_ORDER_MARGIN_HOURS);

        // Pedidos abandonados não seguram as fotos para sempre.
        $event->orders()->where('status', 'pending')->where('created_at', '<', $pending_cutoff)->update(['status' => 'cancelled']);

        // Chamada externa ao provedor fica fora de transação; é idempotente.
        $this->face_recognition_service->forget_event($event);

        $searches_deleted = 0;
        $files_deleted = 0;

        FaceSearch::query()->where('event_id', $event->id)->chunkById(self::CHUNK_SIZE, function (Collection $face_searches) use (&$searches_deleted, &$files_deleted): void {
            FaceSearch::query()->whereKey($face_searches->modelKeys())->delete();
            $searches_deleted += $face_searches->count();
            $files_deleted += $this->delete_files($face_searches->pluck('selfie_path')->all());
        });

        $photos_deleted = 0;

        $deletable = fn ($query) => $query->whereDoesntHave('order_items', fn ($item_query) => $item_query->whereHas(
            'order',
            fn ($order_query) => $order_query->where('status', 'paid')
                ->orWhere(fn ($pending_query) => $pending_query->where('status', 'pending')->where('created_at', '>=', $pending_cutoff)),
        ));

        $deletable($event->photos())->chunkById(self::CHUNK_SIZE, function (Collection $event_photos) use ($event, $deletable, &$photos_deleted, &$files_deleted): void {
            // A condição se repete no DELETE: um item de pedido criado depois do SELECT segura a foto.
            $deletable(EventPhoto::query()->whereKey($event_photos->modelKeys()))->delete();
            $remaining_ids = EventPhoto::query()->whereKey($event_photos->modelKeys())->pluck('id')->all();
            $event_photos = $event_photos->reject(fn (EventPhoto $event_photo): bool => in_array($event_photo->id, $remaining_ids, true));
            $photos_deleted += $event_photos->count();
            $files_deleted += $this->delete_originals($event->id, $event_photos->pluck('original_path')->all());
            $files_deleted += $this->photo_processing_service->delete_unreferenced_variants(
                $event->id,
                $event_photos->flatMap(fn (EventPhoto $event_photo) => [$event_photo->thumbnail_path, $event_photo->watermarked_path])->all(),
            );
        });

        return [
            'photos_deleted' => $photos_deleted,
            'photos_kept' => $event->photos()->count(),
            'searches_deleted' => $searches_deleted,
            'files_deleted' => $files_deleted,
        ];
    }

    private function take_offline(Event $event): void
    {
        $cover_will_be_deleted = $event->cover_photo_id !== null
            && ! EventPhoto::query()->whereKey($event->cover_photo_id)->whereHas('order_items.order', fn ($query) => $query->where('status', 'paid'))->exists();

        $event->update([
            'status' => 'archived',
            'closed_at' => $event->closed_at ?? now(),
            'cover_photo_id' => $cover_will_be_deleted ? null : $event->cover_photo_id,
        ]);
    }

    // O original é único por foto, mas confere se alguma foto mantida usa o mesmo arquivo.
    private function delete_originals(int $event_id, array $paths): int
    {
        $paths = array_values(array_unique(array_filter($paths)));
        $still_referenced = EventPhoto::query()
            ->where('event_id', $event_id)
            ->whereIn('original_path', $paths)
            ->pluck('original_path')
            ->all();

        return $this->delete_files(array_diff($paths, $still_referenced));
    }

    private function delete_files(array $paths): int
    {
        $deleted = 0;

        foreach (array_unique(array_filter($paths)) as $path) {
            if ($this->disk()->exists($path) && $this->disk()->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.default'));
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\EventPhoto;
use App\Services\PhotoProcessingService;
use Illuminate\Console\Command;
use Throwable;

class RepairPhotoVariantsCommand extends Command
{
    protected $signature = 'fotx:repair-photo-variants
        {event? : ID ou slug do evento (padrão: todos)}
        {--dry-run : Apenas mostra quantas fotos seriam regeradas}
        {--all : Regera também as fotos já no caminho atual (ex.: miniaturas antigas sem marca d\'água)}';

    protected $description = 'Regera miniaturas e versões com marca d\'água gravadas pelo nome do arquivo, que podiam se sobrescrever.';

    public function handle(PhotoProcessingService $photo_processing_service): int
    {
        $identifier = $this->argument('event');
        $event = null;

        if ($identifier !== null) {
            $event = Event::query()
                ->where('slug', $identifier)
                ->when(ctype_digit((string) $identifier), fn ($query) => $query->orWhere('id', (int) $identifier))
                ->first();

            if (! $event) {
                $this->error("Evento não encontrado: {$identifier}");

                return self::FAILURE;
            }
        }

        $query = EventPhoto::query()
            ->where('status', 'ready')
            ->when($event, fn ($query) => $query->where('event_id', $event->id));

        $repaired = 0;
        $failed = 0;
        $pending = 0;
        $deleted_files = 0;

        $query->chunkById(200, function ($event_photos) use ($photo_processing_service, &$repaired, &$failed, &$pending, &$deleted_files): void {
            foreach ($event_photos as $event_photo) {
                $is_current = $photo_processing_service->has_current_variant_paths($event_photo);

                if (! $this->option('all') && $is_current) {
                    continue;
                }

                $pending++;

                if ($this->option('dry-run')) {
                    continue;
                }

                $previous_paths = [$event_photo->thumbnail_path, $event_photo->watermarked_path];

                try {
                    $event_photo->update($photo_processing_service->build_variants($event_photo));
                } catch (Throwable $exception) {
                    // Foto já no caminho atual (só --all) continua com as versões boas que tinha.
                    if ($is_current) {
                        report($exception);
                        $this->warn("Foto {$event_photo->public_id} não regerada: {$exception->getMessage()}");
                        $failed++;

                        continue;
                    }

                    // A versão antiga pode ser a cópia do original sem marca d'água ou a foto de
                    // outra pessoa com o mesmo nome de arquivo: a foto sai do ar até ser revista.
                    // Os arquivos antigos ficam, porque outra foto ainda pode usá-los.
                    report($exception);
                    $event_photo->update(['status' => 'failed']);
                    $event_photo->batch?->refresh_progress();
                    $this->warn("Foto {$event_photo->public_id} tirada do ar: {$exception->getMessage()}");
                    $failed++;

                    continue;
                }

                $repaired++;
                $deleted_files += $photo_processing_service->delete_unreferenced_variants($event_photo->event_id, $previous_paths);
            }
        });

        if ($this->option('dry-run')) {
            $this->info($this->option('all') ? "Fotos que seriam regeradas: {$pending}" : "Fotos com versões no caminho antigo: {$pending}");

            return self::SUCCESS;
        }

        $this->info("Fotos regeradas: {$repaired}");
        $this->info("Arquivos antigos removidos: {$deleted_files}");

        if ($failed > 0) {
            $this->warn("Fotos com falha: {$failed} (veja os avisos acima)");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

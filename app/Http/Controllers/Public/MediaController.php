<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\EventPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class MediaController extends Controller
{
    public function thumbnail(Request $request, EventPhoto $event_photo): Response
    {
        return $this->serve($request, $event_photo, $event_photo->thumbnail_path);
    }

    public function watermarked(Request $request, EventPhoto $event_photo): Response
    {
        return $this->serve($request, $event_photo, $event_photo->watermarked_path);
    }

    /**
     * A versão pública segue as mesmas regras da página do evento: publicado e, se
     * houver código, liberado na sessão. Link assinado (página de downloads do
     * comprador) e a equipe do evento passam mesmo com o evento fora do ar.
     */
    private function serve(Request $request, EventPhoto $event_photo, ?string $path): Response
    {
        abort_if($event_photo->status !== 'ready' || blank($path), 404);

        $event = $event_photo->event;
        $is_public = $event->status === 'published' && $event->is_unlocked_for_session();

        abort_unless($is_public || $request->hasValidSignature() || $request->user()?->can('view', $event), 404);

        return Storage::disk(config('filesystems.default'))->response($path, null, [
            'X-Robots-Tag' => 'noindex, noimageindex',
        ]);
    }
}

<?php

namespace App\Models;

use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

#[Fillable(['user_id', 'name', 'slug', 'event_date', 'location', 'description', 'price_per_photo', 'status', 'public_gallery', 'show_in_catalog', 'has_minors', 'access_code', 'closed_at', 'cover_photo_id'])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // Evento com menores nunca vai para a vitrine nem abre a galeria inteira,
        // seja qual for o caminho que salvou o evento.
        static::saving(function (Event $event): void {
            if ($event->has_minors) {
                if (blank($event->access_code)) {
                    throw new InvalidArgumentException('Evento com menores precisa de código de acesso.');
                }

                $event->show_in_catalog = false;
                $event->public_gallery = false;
            }

            // Evento encerrado já teve as fotos não vendidas apagadas: não volta ao ar.
            if ($event->closed_at && $event->status === 'published') {
                $event->status = 'archived';
            }
        });

        static::created(function (Event $event): void {
            $event->members()->firstOrCreate(
                ['user_id' => $event->user_id],
                ['role' => 'owner'],
            );
        });
    }

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'public_gallery' => 'boolean',
            'show_in_catalog' => 'boolean',
            'has_minors' => 'boolean',
            'closed_at' => 'datetime',
            'price_per_photo' => 'decimal:2',
        ];
    }

    public function photographer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(EventPhoto::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(EventMember::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(PhotoBatch::class);
    }

    public function ready_photos(): HasMany
    {
        return $this->photos()->where('status', 'ready');
    }

    public function cover_photo(): BelongsTo
    {
        return $this->belongsTo(EventPhoto::class, 'cover_photo_id');
    }

    public function searches(): HasMany
    {
        return $this->hasMany(FaceSearch::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->is_admin()) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($user): void {
            $query
                ->where('user_id', $user->id)
                ->orWhereHas('members', fn (Builder $member_query) => $member_query->where('user_id', $user->id));
        });
    }

    /**
     * Eventos que o fotógrafo autorizou aparecer na vitrine pública. Sem o opt-in,
     * o evento só é acessado por quem tem o link.
     */
    public function scopeInCatalog(Builder $query): Builder
    {
        return $query
            ->where('status', 'published')
            ->where('show_in_catalog', true)
            ->where('has_minors', false)
            ->whereNull('access_code');
    }

    public function requires_access_code(): bool
    {
        return filled($this->access_code);
    }

    // A busca facial indexa o rosto de todos que aparecem nas fotos: em evento com menores fica desligada.
    public function face_search_enabled(): bool
    {
        return ! $this->has_minors;
    }

    /**
     * A sessão guarda o hash do código digitado: se o fotógrafo trocar o código,
     * quem entrou com o anterior precisa digitar de novo.
     */
    public function is_unlocked_for_session(): bool
    {
        return ! $this->requires_access_code()
            || hash_equals($this->access_code_hash(), (string) session()->get($this->access_session_key()));
    }

    public function unlock_with(string $code): bool
    {
        if (! hash_equals(self::normalize_access_code((string) $this->access_code), self::normalize_access_code($code))) {
            return false;
        }

        session()->put($this->access_session_key(), $this->access_code_hash());

        return true;
    }

    public static function normalize_access_code(string $code): string
    {
        return mb_strtoupper(trim($code));
    }

    private function access_code_hash(): string
    {
        return hash('sha256', $this->id.'|'.self::normalize_access_code((string) $this->access_code));
    }

    private function access_session_key(): string
    {
        return "event_access.{$this->id}";
    }

    public function member_for(User $user): ?EventMember
    {
        if ($this->relationLoaded('members')) {
            return $this->members->firstWhere('user_id', $user->id);
        }

        return $this->members()->where('user_id', $user->id)->first();
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    public function public_url(): string
    {
        return route('public.events.show', $this->slug);
    }

    public function public_qr_url(): string
    {
        return route('public.events.show', [$this->slug, 'via' => 'qr']);
    }

    public function analytics(): HasMany
    {
        return $this->hasMany(EventAnalytic::class);
    }
}

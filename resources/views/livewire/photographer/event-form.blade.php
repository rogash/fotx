<form wire:submit="save" class="fotx-card space-y-6 p-6">
    <div class="grid gap-5 md:grid-cols-2">
        <div>
            <label class="text-sm font-medium text-slate-700">Nome</label>
            <input wire:model.live="name" class="fotx-input mt-2 w-full" />
            @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Slug</label>
            <input wire:model="slug" class="fotx-input mt-2 w-full" />
            @error('slug') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Data</label>
            <input type="date" wire:model="event_date" class="fotx-input mt-2 w-full" />
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Local</label>
            <input wire:model="location" class="fotx-input mt-2 w-full" />
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Preço por foto</label>
            <input type="number" step="0.01" wire:model="price_per_photo" class="fotx-input mt-2 w-full" />
            @error('price_per_photo') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Status</label>
            <select wire:model="status" class="fotx-input mt-2 w-full">
                <option value="draft">Rascunho</option>
                <option value="published">Publicado</option>
                <option value="archived">Arquivado</option>
            </select>
        </div>
    </div>
    <div>
        <label class="text-sm font-medium text-slate-700">Descrição</label>
        <textarea wire:model="description" rows="5" class="fotx-input mt-2 w-full"></textarea>
    </div>
    <div class="rounded-2xl bg-amber-50 p-4 ring-1 ring-amber-200">
        <label class="flex items-start gap-3">
            <input type="checkbox" wire:model.live="has_minors" class="mt-1 rounded-sm border-amber-300 text-amber-600 focus:ring-amber-600" />
            <span>
                <span class="block text-sm font-semibold text-slate-900">Evento com menores de idade</span>
                <span class="mt-1 block text-sm text-slate-600">Escolas, festas infantis e similares. A galeria passa a exigir o código de acesso, sai da vitrine do Fotx, não mostra todas as fotos e a busca por selfie fica desligada (os rostos não são indexados).</span>
            </span>
        </label>
        <div class="mt-4">
            <label class="text-sm font-medium text-slate-700">Código de acesso {{ $has_minors ? '' : '(opcional)' }}</label>
            <input wire:model="access_code" type="text" maxlength="40" autocomplete="off" class="fotx-input mt-2 w-full uppercase sm:max-w-xs" placeholder="Ex.: TURMA3B-2026" />
            <p class="mt-1 text-xs text-slate-500">Quem abrir o link precisa digitar este código (mínimo 6 caracteres) para ver as fotos. Combine com a escola como entregar aos responsáveis.</p>
            @error('access_code') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
    </div>
    <label class="flex items-start gap-3 rounded-2xl bg-slate-50 p-4 ring-1 ring-slate-200 {{ $has_minors ? 'opacity-50' : '' }}">
        <input type="checkbox" wire:model="public_gallery" @disabled($has_minors) class="mt-1 rounded-sm border-slate-300 text-emerald-600 focus:ring-emerald-600" />
        <span>
            <span class="block text-sm font-semibold text-slate-900">Galeria aberta</span>
            <span class="mt-1 block text-sm text-slate-500">Mostra todas as fotos do evento na página pública, além da busca. Bom para corridas e esportes; em casamentos e festas, prefira deixar só a busca.</span>
        </span>
    </label>
    <label class="flex items-start gap-3 rounded-2xl bg-slate-50 p-4 ring-1 ring-slate-200 {{ $has_minors ? 'opacity-50' : '' }}">
        <input type="checkbox" wire:model="show_in_catalog" @disabled($has_minors) class="mt-1 rounded-sm border-slate-300 text-emerald-600 focus:ring-emerald-600" />
        <span>
            <span class="block text-sm font-semibold text-slate-900">Listar na vitrine do Fotx</span>
            <span class="mt-1 block text-sm text-slate-500">Quando o evento estiver publicado, ele aparece na lista e na busca de eventos do Fotx. Desmarcado, só quem tem o link ou o QR Code encontra a galeria.</span>
        </span>
    </label>
    <div class="flex justify-end gap-3">
        <a href="{{ route('events.index') }}" class="fotx-button-secondary">Cancelar</a>
        <button class="fotx-button-primary">Salvar evento</button>
    </div>
</form>

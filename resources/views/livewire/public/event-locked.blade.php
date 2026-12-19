<main class="min-h-screen bg-slate-50">
    <section class="flex min-h-screen items-center justify-center px-4 py-12">
        <div class="w-full max-w-md rounded-2xl bg-white p-8 text-center shadow-xs ring-1 ring-slate-200 sm:p-10">
            <x-brand.logo class="mx-auto h-8 w-auto" />

            <p class="mt-8 text-sm font-semibold uppercase tracking-[0.18em] text-emerald-700">Galeria protegida</p>
            <h1 class="mt-3 text-2xl font-bold text-slate-950">{{ $event->name }}</h1>
            <p class="mt-3 text-sm leading-6 text-slate-600">
                Para ver as fotos, digite o código de acesso que você recebeu da escola ou do fotógrafo.
            </p>

            <form wire:submit="unlock" class="mt-6 text-left">
                <label for="codigo-acesso" class="text-sm font-medium text-slate-700">Código de acesso</label>
                <input
                    id="codigo-acesso"
                    type="text"
                    wire:model="access_code"
                    maxlength="40"
                    autocomplete="off"
                    autocapitalize="characters"
                    class="fotx-input mt-2 w-full uppercase"
                    autofocus
                />
                @error('access_code') <p class="mt-2 text-sm font-medium text-red-600">{{ $message }}</p> @enderror

                <button class="fotx-button-primary mt-5 w-full py-3.5" wire:loading.attr="disabled" wire:target="unlock">
                    <span wire:loading.remove wire:target="unlock">Ver as fotos</span>
                    <span wire:loading wire:target="unlock">Conferindo...</span>
                </button>
            </form>
        </div>
    </section>
</main>

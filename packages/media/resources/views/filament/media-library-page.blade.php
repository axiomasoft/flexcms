<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-[14rem_1fr_18rem]" data-media-explorer="3-pane">
        <aside class="rounded-xl border border-gray-200 p-3 dark:border-gray-800" data-pane="folders">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Folders</h3>
            <ul class="mt-2 space-y-1 text-sm">
                <li><button type="button" wire:click="$set('activeFolder', 'all')" class="w-full rounded px-2 py-1 text-left">All media</button></li>
                <li><button type="button" wire:click="$set('activeFolder', 'public')" class="w-full rounded px-2 py-1 text-left">Public</button></li>
                <li><button type="button" wire:click="$set('activeFolder', 'protected')" class="w-full rounded px-2 py-1 text-left">Protected</button></li>
                <li><button type="button" wire:click="$set('activeFolder', 'private')" class="w-full rounded px-2 py-1 text-left">Private</button></li>
            </ul>
        </aside>

        <section class="min-w-0" data-pane="grid">
            {{ $this->table }}
        </section>

        <aside class="rounded-xl border border-gray-200 p-3 dark:border-gray-800" data-pane="inspector">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Inspector</h3>
            <div class="mt-3 space-y-2 text-xs"
                 x-data="{ x: @entangle('focalX'), y: @entangle('focalY') }">
                <p>Focal point (0..1)</p>
                <div class="grid grid-cols-2 gap-2">
                    <label>
                        <span>X</span>
                        <input type="number" step="0.01" min="0" max="1" x-model.number="x" class="mt-1 w-full rounded border px-2 py-1" />
                    </label>
                    <label>
                        <span>Y</span>
                        <input type="number" step="0.01" min="0" max="1" x-model.number="y" class="mt-1 w-full rounded border px-2 py-1" />
                    </label>
                </div>
            </div>
        </aside>
    </div>
</x-filament-panels::page>

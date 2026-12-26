<x-filament-panels::page>
    @livewire('content.edit-page', [
        'nodeId' => $this->nodeId,
        'locale' => $this->locale,
    ])
</x-filament-panels::page>

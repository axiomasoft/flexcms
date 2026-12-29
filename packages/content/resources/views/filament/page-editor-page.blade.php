<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
        <div>
            @livewire('content.edit-page', [
                'nodeId' => $this->nodeId,
                'locale' => $this->locale,
            ])
        </div>
        <livewire:flexcms-block-inspector :key="'inspector-'.$this->nodeId" :node-id="$this->nodeId" :locale="$this->locale" />
    </div>
</x-filament-panels::page>

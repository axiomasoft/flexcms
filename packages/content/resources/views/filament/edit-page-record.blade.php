<x-filament-panels::page>
    <div class="space-y-6">
        {{ $this->content }}
        <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
            <div>
                @livewire('content.edit-page', [
                    'nodeId' => $this->editorNodeId(),
                    'locale' => $this->locale,
                ])
            </div>
            <livewire:flexcms-block-inspector :key="'inspector-'.$this->editorNodeId()" :node-id="$this->editorNodeId()" :locale="$this->locale" />
        </div>
    </div>
</x-filament-panels::page>

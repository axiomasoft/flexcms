<x-filament-panels::page>
    <div class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        @php($settings = $this->currentSettings())
        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <dt class="text-sm font-medium text-gray-500">Site name</dt>
                <dd class="mt-1 text-sm">{{ $settings['siteName'] ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">Tagline</dt>
                <dd class="mt-1 text-sm">{{ $settings['tagline'] ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">Default theme</dt>
                <dd class="mt-1 text-sm">{{ $settings['defaultTheme'] ?? 'agency' }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">Footer text</dt>
                <dd class="mt-1 text-sm">{{ $settings['footerText'] ?? '—' }}</dd>
            </div>
        </dl>
    </div>
</x-filament-panels::page>

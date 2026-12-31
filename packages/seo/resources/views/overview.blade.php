<x-filament-panels::page>
    <div class="space-y-6" data-seo-overview>
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-700 dark:bg-gray-900" data-seo-preview>
            <h2 class="text-base font-semibold">{{ $this->getTitle() }}</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Manage title templates, indexing defaults, and encrypted verification tokens.
            </p>
        </div>

        <form wire:submit.prevent="saveSettings" class="space-y-4">
            <div>
                <label class="block text-sm font-medium" for="seo-title-template">Title Template</label>
                <input
                    id="seo-title-template"
                    type="text"
                    wire:model="settingsState.titleTemplate"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900"
                />
            </div>

            <div class="flex items-center gap-2">
                <input
                    id="seo-robots-indexing"
                    type="checkbox"
                    wire:model="settingsState.robotsIndexing"
                />
                <label class="text-sm font-medium" for="seo-robots-indexing">Allow search indexing</label>
            </div>

            <div>
                <label class="block text-sm font-medium" for="seo-yandex-verification">Yandex Verification Code</label>
                <input
                    id="seo-yandex-verification"
                    type="text"
                    wire:model="settingsState.yandexVerification"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900"
                />
            </div>

            <div>
                <label class="block text-sm font-medium" for="seo-analytics-token">Analytics API Token</label>
                <input
                    id="seo-analytics-token"
                    type="password"
                    autocomplete="off"
                    placeholder="••••"
                    wire:model="settingsState.analyticsApiToken"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900"
                />
            </div>

            <button
                type="submit"
                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white"
            >
                Save SEO Settings
            </button>
        </form>
    </div>
</x-filament-panels::page>

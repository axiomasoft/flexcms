<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\AdminKit\Foundation\FormSlotCoordinator;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Panels\Data\SlotState;
use FlexCMS\Panels\Registries\NavigationRegistry;
use Illuminate\Database\ConnectionInterface;
use Livewire\Attributes\Locked;

final class PageEditorPage extends Page
{
    use AuthorizesPage;

    public const string SLOT_REGION = 'content.document.edit';

    public const string SLOT_FORM_TABS = 'content.document.form.tabs';

    /** @var list<string> */
    public const array SLOT_REGIONS = [
        self::SLOT_REGION,
        self::SLOT_FORM_TABS,
    ];

    protected static ?string $slug = 'pages/{nodeId}/visual';

    protected static ?string $azguardKey = 'page-visual-editor';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'content::filament.page-editor-page';

    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $locale = 'ru';

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public function getTitle(): string
    {
        return self::t('admin.pages.actions.edit');
    }

    public function mount(string $nodeId): void
    {
        $this->nodeId = $nodeId;
        $requestedLocale = request()->query('locale');
        if (is_string($requestedLocale) && $requestedLocale !== '') {
            $this->locale = $requestedLocale;
        } elseif (app()->bound(ExecutionContext::class)) {
            $this->locale = app(ExecutionContext::class)->locale;
        }
    }

    /**
     * Returns all mounted Filament slot contributions targeting this editor.
     *
     * @return list<SlotContribution>
     */
    public function mountedSlots(): array
    {
        if (! app()->bound(FormSlotCoordinator::class)) {
            return [];
        }

        return app(FormSlotCoordinator::class)->slotsForRegions(self::SLOT_REGIONS);
    }

    /**
     * Hydrates all mounted `FormSlotHandler` slots for the active page document.
     *
     * @param  array<string, mixed>  $hostData
     * @return array{
     *     contributions: list<SlotContribution>,
     *     schemas: array<string, list<mixed>>,
     *     states: array<string, SlotState>,
     * }
     */
    public function hydrateSlots(ExecutionContext $ctx, array $hostData = []): array
    {
        if (! app()->bound(FormSlotCoordinator::class)) {
            return [
                'contributions' => [],
                'schemas' => [],
                'states' => [],
            ];
        }

        $slotContext = new SlotContext(
            slotId: self::SLOT_REGION,
            entityType: 'content.document',
            entityId: $this->nodeId,
            executionContext: $ctx,
            locale: $this->locale,
            hostData: $hostData,
        );

        return app(FormSlotCoordinator::class)->hydrateAll(self::SLOT_REGIONS, $slotContext);
    }

    /**
     * Persists the host draft and any dirty `Atomic` slots inside a single DB transaction.
     *
     * @param  array<string, mixed>  $formData
     * @param  callable(array<string, mixed>): mixed  $persistHost
     * @param  array<string, int>  $expectedSlotVersions
     * @return array{hostResult: mixed, persistedSlots: list<string>, outboxSlots: list<string>}
     */
    public function persistDraftWithSlots(
        ConnectionInterface $connection,
        ExecutionContext $ctx,
        array $formData,
        callable $persistHost,
        array $expectedSlotVersions = [],
    ): array {
        if (! app()->bound(FormSlotCoordinator::class)) {
            unset($formData['slots']);

            return [
                'hostResult' => $persistHost($formData),
                'persistedSlots' => [],
                'outboxSlots' => [],
            ];
        }

        $rawConnectionName = method_exists($connection, 'getName') ? $connection->getName() : null;
        $slotContext = new SlotContext(
            slotId: self::SLOT_REGION,
            entityType: 'content.document',
            entityId: $this->nodeId,
            executionContext: $ctx,
            hostConnection: is_string($rawConnectionName) ? $rawConnectionName : null,
            locale: $this->locale,
            hostData: $formData,
        );

        return app(FormSlotCoordinator::class)->persistTransactionally(
            connection: $connection,
            regions: self::SLOT_REGIONS,
            baseContext: $slotContext,
            formData: $formData,
            persistHost: $persistHost,
            expectedSlotVersions: $expectedSlotVersions,
        );
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(self::t('admin.common.actions.back'))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(PagesPage::getUrl()),
            Action::make('preview')
                ->label(self::t('admin.pages.actions.preview'))
                ->icon(Heroicon::OutlinedEye)
                ->color('info')
                ->action(fn () => $this->dispatch('content-editor-preview', nodeId: $this->nodeId, locale: $this->locale)),
            Action::make('save')
                ->label(self::t('admin.common.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('primary')
                ->action(fn () => $this->dispatch('content-editor-save', nodeId: $this->nodeId, locale: $this->locale)),
        ];
    }

    private static function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Contracts\FormSlotHandler;
use Flex\Panels\Contracts\ScopedSearchProvider;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\ScopePath;
use Flex\Panels\Data\ScopeRef;
use Flex\Panels\Data\SearchResultItem;
use Flex\Panels\Data\SlotContext;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Data\SlotState;
use Flex\Panels\Enums\SlotConsistency;
use Flex\Panels\Exceptions\SlotVersionConflictException;
use Flex\Panels\Registries\AppPlacementRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SearchProviderRegistry;
use Flex\Panels\Registries\SettingsFormRegistry;
use Flex\Panels\Registries\SlotRegistry;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use Flex\Sdk\Settings\SettingsDtoContract;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Tenant\Enums\IsolationMode;

final class OpenRegistriesAndSlotsTest extends TestCase
{
    public function test_slot_registry_evolution_form_slot_handler_and_unknown_slot_logging(): void
    {
        $logger = new CapturingLogger;
        $registry = new SlotRegistry($logger);

        $seoSlot = new SlotContribution(
            slot: 'content.document.form.tabs',
            component: 'SeoMetaTab',
            priority: 80,
            permission: 'seo.meta.edit',
            id: 'seo.meta',
            labelKey: 'seo::tabs.meta',
            renderers: ['filament' => 'SeoMetaTab', 'vue' => 'seo/meta-tab'],
            readOperationId: 'seo.meta.read',
            writeOperationId: 'seo.meta.update',
            consistency: SlotConsistency::Atomic,
            version: 2,
        );
        $lowSlot = new SlotContribution(
            slot: 'content.document.form.tabs',
            component: 'LowTab',
            priority: 10,
            id: 'low.tab',
        );
        $orphanSlot = new SlotContribution(
            slot: 'store.product.form.tabs',
            component: 'StoreTab',
            priority: 50,
            id: 'store.tab',
        );

        $registry->register($lowSlot)->register($seoSlot)->register($orphanSlot);

        $sorted = $registry->slotsFor('content.document.form.tabs');
        self::assertSame(['seo.meta', 'low.tab'], array_map(static fn (SlotContribution $s): string => $s->slotKey(), $sorted));
        self::assertSame('seo/meta-tab', $seoSlot->rendererFor('vue'));
        self::assertSame('SeoMetaTab', $seoSlot->rendererFor('filament'));
        self::assertCount(1, $registry->slotsFor('content.document.form.tabs', surface: 'vue'));

        // Inert handling for unknown host slot (Store not installed).
        self::assertSame(1, $registry->logUnknownSlots(['content.document.form.tabs']));
        self::assertCount(1, $logger->messages);
        self::assertSame('store.product.form.tabs', $logger->messages[0]['context']['slot'] ?? null);

        // Extract slots.* payload before host save.
        $formData = ['title' => 'Home', 'slots' => ['seo.meta' => ['title' => 'SEO Home']]];
        $extracted = $registry->extractSlotPayloads($formData);
        self::assertSame(['title' => 'Home'], $formData);
        self::assertSame(['seo.meta' => ['title' => 'SEO Home']], $extracted);
        self::assertSame('slots.seo.meta.title', $registry->prefixStatePath('seo.meta', 'title'));

        // Atomic vs Outbox DB connection compatibility.
        $atomicHandler = new StubFormSlotHandler(SlotConsistency::Atomic);
        $outboxHandler = new StubFormSlotHandler(SlotConsistency::Outbox);
        $registry->assertConsistencyCompatible($atomicHandler, 'pgsql', 'pgsql');
        $registry->assertConsistencyCompatible($outboxHandler, 'pgsql', 'crm_pgsql');

        $conflict = SlotVersionConflictException::forSlot('seo', 2, 3);
        self::assertSame(409, $conflict->getCode());
        self::assertSame(SlotVersionConflictException::ERROR_CODE, 'version_conflict');
        self::assertSame('slot:seo', $conflict->source);

        $hostConflict = SlotVersionConflictException::forHost(5, 6);
        self::assertSame('host', $hostConflict->source);

        $this->expectException(InvalidArgumentException::class);
        $registry->assertConsistencyCompatible($atomicHandler, 'pgsql', 'other_pgsql');
    }

    public function test_settings_schema_registry_and_scope_path_enforce_secret_and_levels(): void
    {
        $registry = (new SettingsFormRegistry)->registerDto('seo', SampleSeoSettingsDto::class);

        self::assertTrue($registry->foundation()->isSecret('seo', 'apiKey'));
        self::assertTrue($registry->isPublicSafe('seo', 'titleTemplate'));
        self::assertSame(['global', 'site'], $registry->allowedLevels('seo', 'titleTemplate'));
        self::assertSame([SampleSeoSettingsDto::class], $registry->dtoClassesFor('seo'));
        self::assertCount(2, $registry->contributionsByCategory('seo'));

        $ctx = self::makeContext('site-a');
        $sitePath = ScopePath::fromExecutionContext($ctx);
        $tenantPath = new ScopePath([ScopeRef::global(), ScopeRef::tenant($ctx->tenantId)]);

        self::assertTrue($registry->validateScopePath('seo', 'titleTemplate', $sitePath));
        self::assertFalse($registry->validateScopePath('seo', 'titleTemplate', $tenantPath));
        self::assertSame('site', $sitePath->leaf()->scopeType);
        self::assertSame('global', $sitePath->root()->scopeType);
        self::assertCount(3, $sitePath->toCascadeChain());

        $this->expectException(SettingSecretDowngradeException::class);
        $registry->foundation()->resolveFlags('site', 'seo', 'apiKey', requestedSecret: false);
    }

    public function test_search_provider_registry_and_scopes_to_active_scope(): void
    {
        $ctxA = self::makeContext('site-a');
        $provider = new StubScopedSearchProvider;
        $registry = (new SearchProviderRegistry)->register($provider);

        $results = $registry->search('alpha', $ctxA);
        self::assertArrayHasKey('Articles', $results);
        self::assertCount(1, $results['Articles']);
        self::assertSame('workspace_id', $provider->scopeColumn());
        self::assertSame('site-a', $provider->scopeId($ctxA));

        $denied = $registry->search('alpha', $ctxA, permissionChecker: static fn (string $p): bool => false);
        self::assertSame([], $denied);

        // Verify ScopesToActiveScope injects WHERE clause with custom scopeColumn/scopeId before SQL execution.
        $builder = self::makeEloquentBuilder(new CustomScopedModel);
        WorkspaceScopedResource::applyActiveScope($builder, $ctxA);
        $wheres = $builder->getQuery()->wheres;
        self::assertCount(2, $wheres);
        $first = $wheres[0];
        $second = $wheres[1];
        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertSame('articles.installation_id', $first['column'] ?? null);
        self::assertSame('inst-1', $first['value'] ?? null);
        self::assertSame('articles.workspace_id', $second['column'] ?? null);
        self::assertSame('ws-site-a', $second['value'] ?? null);

        // A model that does not list its scope columns as fillable is scoped just the same.
        $unlisted = self::makeEloquentBuilder(new GuardedScopedModel);
        WorkspaceScopedResource::applyActiveScope($unlisted, $ctxA);
        self::assertSame(
            ['articles.installation_id', 'articles.workspace_id'],
            array_column($unlisted->getQuery()->wheres, 'column'),
        );
    }

    public function test_active_scope_sees_no_rows_without_context_and_skips_only_columns_declared_null(): void
    {
        $previous = Container::getInstance();
        Container::setInstance(new Container);

        try {
            $builder = self::makeEloquentBuilder(new CustomScopedModel);
            WorkspaceScopedResource::applyActiveScope($builder);
            self::assertSame(['1 = 0'], array_column($builder->getQuery()->wheres, 'sql'));
        } finally {
            Container::setInstance($previous);
        }

        $builder = self::makeEloquentBuilder(new CustomScopedModel);
        InstallationWideResource::applyActiveScope($builder, self::makeContext('site-a'));
        self::assertSame(['articles.installation_id'], array_column($builder->getQuery()->wheres, 'column'));
    }

    public function test_replayed_module_contribution_never_duplicates_a_slot(): void
    {
        $slots = new SlotRegistry;
        $contribution = new PanelContribution(
            moduleId: 'acme/reviews',
            slots: [new SlotContribution(slot: 'content.document.form.tabs', component: 'ReviewsTab', id: 'reviews')],
            requiredFeature: 'reviews',
            panels: ['admin'],
        );

        // Octane flushes PanelContributionRegistry per request while SlotRegistry lives as long as the worker.
        (new PanelContributionRegistry(slots: $slots))->register($contribution);
        (new PanelContributionRegistry(slots: $slots))->register($contribution);

        self::assertCount(1, $slots->slotsFor('content.document.form.tabs'));
        self::assertCount(1, $slots->slotsFor('content.document.form.tabs', panelId: 'admin'));
        self::assertSame([], $slots->slotsFor('content.document.form.tabs', panelId: 'partners'));
        self::assertSame([], $slots->slotsFor('content.document.form.tabs', featureChecker: static fn (string $f): bool => $f !== 'reviews'));
    }

    public function test_module_with_two_settings_dtos_keeps_both_and_ignores_octane_replay(): void
    {
        $settings = new SettingsFormRegistry;
        $contribution = new PanelContribution(
            moduleId: 'acme/seo',
            panels: ['admin'],
            settingsDtoClasses: [
                SampleSeoSettingsDto::class,
                SampleSitemapSettingsDto::class,
            ],
        );

        (new PanelContributionRegistry(settingsSchemas: $settings))->register($contribution);

        self::assertSame(
            [SampleSeoSettingsDto::class, SampleSitemapSettingsDto::class],
            $settings->dtoClassesFor('acme/seo'),
        );
        self::assertCount(2, $settings->schemasFor('acme/seo'));
        self::assertCount(2, $settings->dtoSchemasFor('acme/seo'));

        $merged = $settings->schemaFor('acme/seo');
        self::assertIsArray($merged);
        self::assertIsArray($merged['properties'] ?? null);
        self::assertArrayHasKey('titleTemplate', $merged['properties']);
        self::assertArrayHasKey('apiKey', $merged['properties']);
        self::assertArrayHasKey('includeLastMod', $merged['properties']);
        self::assertTrue($settings->foundation()->isSecret('acme/seo', 'apiKey'));
        self::assertTrue($settings->isPublicSafe('acme/seo', 'titleTemplate'));
        self::assertTrue($settings->isPublicSafe('acme/seo', 'includeLastMod'));
        self::assertCount(3, $settings->contributions());

        // Simulate Octane per-request flush + direct replay registration.
        (new PanelContributionRegistry(settingsSchemas: $settings))->register($contribution);
        $settings->registerDto('acme/seo', SampleSeoSettingsDto::class);
        $settings->registerDto('acme/seo', SampleSitemapSettingsDto::class);

        self::assertSame(
            [SampleSeoSettingsDto::class, SampleSitemapSettingsDto::class],
            $settings->dtoClassesFor('acme/seo'),
        );
        self::assertCount(2, $settings->schemasFor('acme/seo'));
        self::assertCount(3, $settings->contributions());
    }

    public function test_app_placement_registry_loads_aot_snapshot_and_emits_ui_bootstrap_v1(): void
    {
        $placement = new AppPlacementDescriptor(
            placementId: 'files.entity.tab',
            appSlug: 'files',
            slot: PlacementSlot::ENTITY_CARD_TAB,
            surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
            title: 'Files',
            entrypoint: 'files/entity-tab',
            requiredAppSlot: 'app:files',
            requiredPermission: 'files.document.view',
            targetEntityTypes: ['content.document'],
            sortOrder: 40,
        );

        $snapshot = [
            'modules' => [
                ['placements' => [$placement->toArray()]],
            ],
        ];

        $tmpFile = sys_get_temp_dir().'/modules-snapshot-'.bin2hex(random_bytes(5)).'.json';
        file_put_contents($tmpFile, json_encode($snapshot, JSON_THROW_ON_ERROR));

        try {
            $registry = (new AppPlacementRegistry)->loadFromSnapshotFile($tmpFile);
            self::assertCount(1, $registry->forSlot(PlacementSlot::ENTITY_CARD_TAB, entityType: 'content.document'));
            self::assertCount(0, $registry->forSlot(PlacementSlot::ENTITY_CARD_TAB, entityType: 'sales.order'));

            self::assertSame([], $registry->toUiBootstrapPayload()['placements']);
            self::assertSame([], $registry->toUiBootstrapPayload(permissionChecker: static fn (): bool => true)['placements']);
            self::assertSame($placement->toArray(), $registry->all()[0]->toArray());
            $payload = $registry->toUiBootstrapPayload(
                entitlementChecker: static fn (string $slot): bool => $slot === 'app:files',
                permissionChecker: static fn (string $perm): bool => $perm === 'files.document.view',
            );
            self::assertSame(AppPlacementRegistry::BOOTSTRAP_SCHEMA, $payload['schema']);
            self::assertCount(1, $payload['placements']);

            $filtered = $registry->toUiBootstrapPayload(
                entitlementChecker: static fn (string $slot): bool => false,
            );
            self::assertSame([], $filtered['placements']);

            $malformed = $placement->toArray();
            $malformed['requiredPermission'] = false;
            $this->expectException(InvalidArgumentException::class);
            (new AppPlacementRegistry)->loadFromSnapshotArray(['placements' => [$malformed]]);
        } finally {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    private static function makeContext(string $scopeId): ExecutionContext
    {
        return new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', $scopeId),
            locale: 'en',
            channel: 'admin',
            restoreEpoch: str_repeat('a', 64),
            appId: 'app-cms',
        );
    }

    /** @return Builder<Model> */
    private static function makeEloquentBuilder(Model $model): Builder
    {
        $conn = new Connection(static fn (): never => throw new RuntimeException('No PDO connection expected.'));
        $query = new QueryBuilder($conn, new Grammar($conn), new Processor);
        $builder = new Builder($query);
        $builder->setModel($model);

        return $builder;
    }
}

final class CapturingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $messages = [];

    /** @param array<mixed> $context */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->messages[] = [
            'level' => is_scalar($level) ? (string) $level : '',
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final readonly class StubFormSlotHandler implements FormSlotHandler
{
    public function __construct(private SlotConsistency $mode) {}

    public function schema(SlotContext $context): array
    {
        return [];
    }

    public function hydrate(SlotContext $context): SlotState
    {
        return new SlotState([], 1);
    }

    public function persist(SlotContext $context, array $dirty, int $expectedVersion): void {}

    public function consistency(): SlotConsistency
    {
        return $this->mode;
    }
}

final readonly class SampleSeoSettingsDto implements SettingsDtoContract
{
    public function __construct(
        public string $titleTemplate = '%s | Site',
        public ?string $apiKey = null,
    ) {}

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'titleTemplate' => [
                    'type' => 'string',
                    'title' => 'Title Template',
                    'x-flex-category' => 'seo',
                    'x-flex-public-safe' => true,
                    'x-flex-levels' => ['global', 'site'],
                ],
                'apiKey' => [
                    'type' => 'string',
                    'title' => 'Search API Key',
                    'x-flex-category' => 'seo',
                    'x-flex-secret' => true,
                ],
            ],
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(
            titleTemplate: is_string($data['titleTemplate'] ?? null) ? $data['titleTemplate'] : '%s | Site',
            apiKey: is_string($data['apiKey'] ?? null) ? $data['apiKey'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'titleTemplate' => $this->titleTemplate,
            'apiKey' => $this->apiKey,
        ];
    }
}

final class StubScopedSearchProvider implements ScopedSearchProvider
{
    public function id(): string
    {
        return 'articles';
    }

    public function category(): string
    {
        return 'Articles';
    }

    public function scopeColumn(): string
    {
        return 'workspace_id';
    }

    public function scopeId(ExecutionContext $context): string
    {
        return $context->scope->scopeId;
    }

    public function requiredPermission(): string
    {
        return 'articles.view';
    }

    public function search(string $query, ExecutionContext $context, int $limit = 50): array
    {
        return [
            new SearchResultItem(
                title: 'Match: '.$query,
                url: '/articles/1',
                category: 'Articles',
                details: ['scope' => $this->scopeId($context)],
            ),
        ];
    }
}

final class CustomScopedModel extends Model
{
    #[\Override]
    protected $table = 'articles';

    #[\Override]
    protected $fillable = ['installation_id', 'workspace_id', 'title'];
}

final class GuardedScopedModel extends Model
{
    #[\Override]
    protected $table = 'articles';

    #[\Override]
    protected $guarded = [];
}

final class InstallationWideResource
{
    use ScopesToActiveScope;

    public static function scopeColumn(): null
    {
        return null;
    }
}

final class WorkspaceScopedResource
{
    use ScopesToActiveScope;

    public static function scopeColumn(): string
    {
        return 'workspace_id';
    }

    public static function scopeId(ExecutionContext $context): string
    {
        return 'ws-'.$context->scope->scopeId;
    }
}

final readonly class SampleSitemapSettingsDto implements SettingsDtoContract
{
    public function __construct(
        public bool $includeLastMod = true,
    ) {}

    public static function schema(): array
    {
        return [
            'title' => 'Sitemap Settings',
            'type' => 'object',
            'properties' => [
                'includeLastMod' => [
                    'type' => 'boolean',
                    'title' => 'Include Last Modified',
                    'default' => true,
                    'x-flex-public-safe' => true,
                    'x-flex-levels' => ['global', 'site'],
                    'x-flex-category' => 'seo',
                ],
            ],
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(includeLastMod: (bool) ($data['includeLastMod'] ?? true));
    }

    public function toArray(): array
    {
        return ['includeLastMod' => $this->includeLastMod];
    }
}

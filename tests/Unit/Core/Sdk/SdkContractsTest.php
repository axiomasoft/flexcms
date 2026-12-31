<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Sdk;

use Flex\Sdk\Attributes\AllowInTransaction;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Entity\EntityAccessDecision;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use Flex\Sdk\Hierarchy\LtreePathCodec;
use Flex\Sdk\ModuleContract;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use Flex\Sdk\Settings\CascadeEvaluator;
use Flex\Sdk\Settings\CmsSettingsHierarchy;
use Flex\Sdk\Settings\CrmSettingsHierarchy;
use Flex\Sdk\Settings\SettingDefinition;
use Flex\Sdk\Settings\SettingOverrideLayer;
use Flex\Sdk\Settings\SettingsDtoContract;
use Flex\Sdk\Settings\SettingsScopeLevel;
use Flex\Sdk\ValueObjects\DateRangeValue;
use Flex\Sdk\ValueObjects\MoneyString;
use Flex\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SdkContractsTest extends TestCase
{
    public function test_module_contract_supports_declarative_zero_io_implementation(): void
    {
        $module = new class implements ModuleContract
        {
            public function moduleSlug(): string
            {
                return 'content';
            }

            public function homeApp(): string
            {
                return 'web';
            }

            public function composerPackage(): string
            {
                return 'flexcms/content';
            }

            public function ownedSchemas(): array
            {
                return ['cms'];
            }

            public function operationClasses(): array
            {
                return [];
            }

            public function eventConsumers(): array
            {
                return [];
            }

            public function serviceProviderClass(): ?string
            {
                return null;
            }

            public function entityTypeContributors(): array
            {
                return [];
            }

            public function permissionCatalogContributors(): array
            {
                return [];
            }

            public function settingsContributors(): array
            {
                return [];
            }

            public function placements(): array
            {
                return [];
            }

            public function slotContributions(): array
            {
                return [];
            }

            public function adminAssets(): array
            {
                return [];
            }
        };

        self::assertSame('content', $module->moduleSlug());
        self::assertSame('web', $module->homeApp());
        self::assertSame('flexcms/content', $module->composerPackage());
        self::assertNull($module->serviceProviderClass());
        self::assertSame([], $module->slotContributions());
        self::assertSame([], $module->adminAssets());
    }

    public function test_ltree_path_codec_round_trips_and_rejects_cycles(): void
    {
        $encoded = LtreePathCodec::encode(['org', 'sales', 'emea']);
        self::assertSame('org.sales.emea', $encoded);
        self::assertSame(['org', 'sales', 'emea'], LtreePathCodec::decode($encoded));
        self::assertSame('org.sales', LtreePathCodec::parentPath($encoded));
        self::assertSame('emea', LtreePathCodec::leafLabel($encoded));
        self::assertSame('org.sales.emea.north', LtreePathCodec::appendChild($encoded, 'north'));
        self::assertTrue(LtreePathCodec::isAncestorOf('org', $encoded));
        self::assertTrue(LtreePathCodec::isDescendantOf($encoded, 'org.sales'));
        self::assertSame('org.hr.emea', LtreePathCodec::reparentPath($encoded, 'org.hr'));
        self::assertSame('n_01950000000070008000000000000001', LtreePathCodec::uuidToLabel('01950000-0000-7000-8000-000000000001'));

        $this->expectException(InvalidArgumentException::class);
        LtreePathCodec::reparentPath('org.sales', 'org.sales.emea');
    }

    public function test_operation_context_validates_scope_path_deadline_and_wire_caller(): void
    {
        $account = UuidV7::fromString('01950000-0000-7000-8000-000000000001');
        $scope = UuidV7::fromString('01950000-0000-7000-8000-000000000002');
        $actor = UuidV7::fromString('01950000-0000-7000-8000-000000000003');
        $opId = UuidV7::fromString('01950000-0000-7000-8000-000000000004');
        $trace = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

        $ctx = new OperationContext(
            appId: 'cms_web',
            accountId: $account,
            activeScopeId: $scope,
            scopeMode: 'scoped',
            visibleScopeIds: [$scope->value, $scope->value],
            actorId: $actor,
            activeRoleId: null,
            scopePath: 'root.site_a',
            licensedAppSlots: ['app:studio', 'plan:base', 'app:studio'],
            policyEpoch: 3,
            operationId: $opId,
            idempotencyKey: 'idem-1',
            traceparent: $trace,
            deadline: 5_000_000_000,
            channel: 'wire',
            callerApp: 'admin',
            locale: 'en',
        );

        self::assertSame([$scope->value], $ctx->visibleScopeIds);
        self::assertSame(['app:studio', 'plan:base'], $ctx->licensedAppSlots);
        self::assertTrue($ctx->hasLicensedAppSlot('plan:base'));
        self::assertSame(2000, $ctx->remainingBudgetMs(3_000_000_000));
        self::assertFalse($ctx->isExpired(3_000_000_000));
        self::assertTrue($ctx->isExpired(5_000_000_000));
        self::assertSame(0, $ctx->remainingBudgetMs(6_000_000_000));

        $this->expectException(InvalidArgumentException::class);
        new OperationContext(
            appId: 'cms_web',
            accountId: $account,
            activeScopeId: $scope,
            scopeMode: 'scoped',
            visibleScopeIds: [$scope->value],
            actorId: $actor,
            activeRoleId: null,
            scopePath: 'bad..path',
            licensedAppSlots: [],
            policyEpoch: 0,
            operationId: $opId,
            idempotencyKey: null,
            traceparent: $trace,
            deadline: 1_000,
            channel: 'in_process',
        );
    }

    public function test_settings_hierarchies_dto_contract_and_cascade_evaluator(): void
    {
        $cms = new CmsSettingsHierarchy;
        self::assertSame(['global', 'tenant', 'app', 'site'], $cms->levels());
        self::assertSame('global', $cms->defaultLevel());
        self::assertTrue($cms->canOverride('site', 'tenant'));
        self::assertFalse($cms->canOverride('tenant', 'site'));

        $workspace = new CrmSettingsHierarchy;
        self::assertSame(['global', 'plan_app', 'account', 'company', 'department', 'active_role', 'user'], $workspace->levels());
        self::assertSame('global', $workspace->defaultLevel());
        self::assertTrue($workspace->canOverride('user', 'global'));
        self::assertFalse($workspace->canOverride('account', 'company'));

        $dto = new class('light') implements SettingsDtoContract
        {
            public function __construct(public readonly string $theme) {}

            public static function schema(): array
            {
                return [
                    'type' => 'object',
                    'properties' => [
                        'theme' => ['type' => 'string', 'x-flex-levels' => ['global', 'site']],
                    ],
                ];
            }

            public static function fromArray(array $data): static
            {
                $theme = $data['theme'] ?? 'light';

                return new self(is_string($theme) ? $theme : 'light');
            }

            public function toArray(): array
            {
                return ['theme' => $this->theme];
            }
        };
        self::assertSame(['theme' => 'dark'], $dto::fromArray(['theme' => 'dark'])->toArray());
        self::assertArrayHasKey('properties', $dto::schema());

        $def = new SettingDefinition('ui.theme', ['type' => 'string'], 'light', SettingsScopeLevel::GLOBAL, SettingsScopeLevel::USER);
        $evaluated = (new CascadeEvaluator)->evaluate($def, [
            new SettingOverrideLayer(SettingsScopeLevel::ACCOUNT, 'acc-1', 'dark', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::USER, 'usr-1', 'solarized'),
        ]);
        self::assertSame('dark', $evaluated['value']);
        self::assertSame(SettingsScopeLevel::ACCOUNT, $evaluated['effective_level']);
        self::assertTrue($evaluated['locked']);
    }

    public function test_attributes_entity_anti_oracle_placements_and_value_objects(): void
    {
        $allow = new AllowInTransaction('local audit write');
        self::assertSame('local audit write', $allow->reason);

        $op = new Operation('content.pages.publish', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H);
        self::assertSame('content.pages.publish', $op->id);

        $rest = new ExposeRest(HttpMethod::POST, '/pages/publish');
        self::assertSame('/pages/publish', $rest->path);

        $wire = new ExposeWire('/internal/v1/content/pages/publish', ['admin', 'web']);
        self::assertTrue($wire->allowsCaller('admin'));

        $mcp = new ExposeMcp('content_publish_page', 'Publish a page revision.');
        self::assertSame('content_publish_page', $mcp->name);

        $perm = new RequiresPermission('content.pages.publish');
        self::assertSame('content.pages.publish', $perm->permissionKey);

        $ent = new RequiresEntitlement(appSlot: 'plan:pro');
        self::assertSame('plan:pro', $ent->appSlot);

        $ref = EntityRef::of('content.page', '01950000-0000-7000-8000-000000000010');
        self::assertSame('urn:flex:entity:content.page:01950000-0000-7000-8000-000000000010', $ref->toUrn());

        $hidden = EntityAccessDecision::hidden(EntityTypeKey::fromString('content.page'), $ref->id);
        self::assertFalse($hidden->visible);
        self::assertFalse($hidden->allows('view'));

        $descriptor = new EntityTypeDescriptor(
            typeKey: $ref->type,
            ownerApp: 'web',
            qualifiedTable: 'cms.pages',
            displayName: 'Page',
            retentionProfile: new RetentionProfile('standard', false, 0),
        );
        self::assertSame('web', $descriptor->ownerApp);

        $placement = new AppPlacementDescriptor(
            placementId: 'content.nav.pages',
            appSlug: 'content',
            slot: PlacementSlot::LEFT_NAV_PRIMARY,
            surfaceMode: PlacementSurfaceMode::NATIVE_FILAMENT,
            title: 'Pages',
            entrypoint: 'pages.index',
            requiredAppSlot: 'plan:base',
            requiredPermission: 'content.pages.read',
        );
        self::assertSame(PlacementSurfaceMode::NATIVE_FILAMENT, $placement->surfaceMode);

        self::assertFalse(MoneyString::of('12.50', 'USD')->isNegative());
        self::assertTrue((new DateRangeValue('2026-01-01', '2026-12-31'))->containsIso('2026-06-15'));
    }
}

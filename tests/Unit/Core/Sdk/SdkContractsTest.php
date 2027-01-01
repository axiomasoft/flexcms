<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Sdk;

use Flex\Sdk\Attributes\AllowInTransaction;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use Flex\Sdk\Placements\WithPlacements;
use Flex\Sdk\Settings\CmsSettingsHierarchy;
use Flex\Sdk\Settings\SettingsDtoContract;
use Flex\Sdk\Settings\SettingsScopeHierarchy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SdkContractsTest extends TestCase
{
    public function test_with_placements_facet_supports_declarative_zero_io_implementation(): void
    {
        $module = new class implements WithPlacements
        {
            public function placements(): array
            {
                return [];
            }
        };

        self::assertSame([], $module->placements());
    }

    public function test_cms_settings_hierarchy_and_dto_contract(): void
    {
        $cms = new CmsSettingsHierarchy;
        self::assertInstanceOf(SettingsScopeHierarchy::class, $cms);
        self::assertSame(['global', 'tenant', 'app', 'site'], $cms->levels());
        self::assertSame('global', $cms->defaultLevel());
        self::assertTrue($cms->canOverride('site', 'tenant'));
        self::assertTrue($cms->canOverride('app', 'app'));
        self::assertFalse($cms->canOverride('tenant', 'site'));
        self::assertFalse($cms->canOverride('unknown', 'global'));
        self::assertFalse($cms->canOverride('site', 'unknown'));

        $dto = new readonly class('light') implements SettingsDtoContract
        {
            public function __construct(public string $theme) {}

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
    }

    public function test_allow_in_transaction_attribute_and_app_placement_descriptor_invariants(): void
    {
        $allow = new AllowInTransaction('local audit write');
        self::assertSame('local audit write', $allow->reason);

        $native = new AppPlacementDescriptor(
            placementId: 'content.nav.pages',
            appSlug: 'content',
            slot: PlacementSlot::LEFT_NAV_PRIMARY,
            surfaceMode: PlacementSurfaceMode::NATIVE_FILAMENT,
            title: 'Pages',
            entrypoint: 'pages.index',
            requiredAppSlot: 'plan:base',
            requiredPermission: 'content.pages.read',
        );
        self::assertSame(PlacementSurfaceMode::NATIVE_FILAMENT, $native->surfaceMode);

        $iframe = new AppPlacementDescriptor(
            placementId: 'crm.entity.sidebar',
            appSlug: 'crm',
            slot: PlacementSlot::ENTITY_CARD_TAB,
            surfaceMode: PlacementSurfaceMode::SANDBOXED_IFRAME,
            title: 'Deals',
            entrypoint: 'https://crm.example.test/embed/deals',
            requiredAppSlot: 'addon:deals',
            requiredPermission: 'crm.deals.read',
            targetEntityTypes: ['crm.contact', 'crm.company'],
            sortOrder: 10,
        );
        self::assertSame(['crm.contact', 'crm.company'], $iframe->targetEntityTypes);

        foreach ([
            ['malformed app slot', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('bad.app.slot', 'app', PlacementSlot::LEFT_NAV_PRIMARY, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', requiredAppSlot: 'invalid')],
            ['malformed permission', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('bad.perm.key', 'app', PlacementSlot::LEFT_NAV_PRIMARY, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', requiredPermission: 'invalid')],
            ['malformed target entity type', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('bad.entity.key', 'app', PlacementSlot::ENTITY_CARD_TAB, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', targetEntityTypes: ['INVALID'])],
            ['duplicate target entity type', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('dup.entity.key', 'app', PlacementSlot::ENTITY_CARD_TAB, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', targetEntityTypes: ['crm.contact', 'crm.contact'])],
            ['target entity type on global slot', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('global.with.target', 'app', PlacementSlot::LEFT_NAV_PRIMARY, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', targetEntityTypes: ['crm.contact'])],
            ['non-https sandboxed iframe', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('bad.iframe.url', 'app', PlacementSlot::LEFT_NAV_PRIMARY, PlacementSurfaceMode::SANDBOXED_IFRAME, 'Bad', 'http://crm.example.test/embed')],
            ['negative sortOrder', static fn (): AppPlacementDescriptor => new AppPlacementDescriptor('bad.sort.order', 'app', PlacementSlot::LEFT_NAV_PRIMARY, PlacementSurfaceMode::NATIVE_FILAMENT, 'Bad', 'bad.index', sortOrder: -1)],
        ] as [$label, $factory]) {
            try {
                $factory();
                self::fail("Expected InvalidArgumentException for {$label}.");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Closure;
use Flex\Sdk\Access\FieldAccessMode;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;
use Flex\Sdk\Entity\EntityAccessDecision;
use Flex\Sdk\Entity\EntityAccessRequestItem;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntitySummaryItem;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use Flex\Sdk\Events\ConsumerRegistration;
use Flex\Sdk\ModuleContract;
use Flex\Sdk\Placements\WithPlacements;
use Flex\Sdk\ValueObjects\DateRangeValue;
use Flex\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SharedSdkDomainTest extends TestCase
{
    private const string ID = '01950000-0000-7000-8000-00000000001a';

    public function test_module_compilation_needs_no_application_or_handler_autoloading(): void
    {
        self::assertSame(
            WithPlacements::class,
            (new \ReflectionMethod(ModuleContract::class, 'placements'))->getDeclaringClass()->getName(),
        );
        $module = self::createStub(ModuleContract::class);
        $module->method('entityTypeContributors')->willReturn([EntityTypeContributor::class]);
        $module->method('permissionCatalogContributors')->willReturn([PermissionCatalogContributor::class]);
        $subscription = new ConsumerRegistration(
            consumerName: 'content.search',
            eventType: 'content.page.published.v1',
            handlerClass: 'Host\Search\IndexPage',
            maxBatchSize: 500,
            orderedByAggregate: false,
        );
        $module->method('eventConsumers')->willReturn([$subscription]);

        self::assertSame(EntityTypeContributor::class, $module->entityTypeContributors()[0]);
        self::assertSame(PermissionCatalogContributor::class, $module->permissionCatalogContributors()[0]);
        self::assertSame('Host\Search\IndexPage', $module->eventConsumers()[0]->handlerClass);
        self::assertFalse(class_exists($subscription->handlerClass, false));
        self::assertFalse($subscription->orderedByAggregate);
    }

    public function test_permissions_distinguish_read_write_and_masked_projection(): void
    {
        $permission = new PermissionDefinition(
            key: 'content.page.publish',
            domain: 'content',
            title: 'Publish pages',
            description: 'Publish an approved revision.',
            supportedScopes: ['account', 'resource'],
            requiredAppSlot: 'app:editor',
            sensitive: true,
        );
        $preset = new RolePresetGrant('editor', [$permission->key]);
        self::assertFalse($preset->assignByDefault);
        self::assertSame(['content.page.publish'], $preset->permissionKeys);
        self::assertTrue(FieldAccessMode::EDITABLE->allowsWrite());
        self::assertFalse(FieldAccessMode::READ_ONLY->allowsWrite());
        self::assertTrue(FieldAccessMode::READ_ONLY->exposesRawValue());
        foreach ([FieldAccessMode::HIDDEN, FieldAccessMode::MASKED] as $mode) {
            self::assertFalse($mode->allowsWrite());
            self::assertFalse($mode->exposesRawValue());
        }
    }

    public function test_typed_references_preserve_identity_across_requests_and_redacted_summaries(): void
    {
        $ref = EntityRef::of('content.page', self::ID);
        $id = UuidV7::fromString(self::ID);
        self::assertTrue($ref->equals(new EntityRef(EntityTypeKey::fromString('content.page'), $id)));
        self::assertSame('content', $ref->type->domain());
        self::assertSame('page', $ref->type->entity());
        self::assertSame('urn:flex:entity:content.page:'.self::ID, $ref->toUrn());
        self::assertSame(self::ID, (string) $id);

        $descriptor = new EntityTypeDescriptor(
            typeKey: $ref->type,
            ownerApp: 'editor',
            qualifiedTable: 'public.content_records',
            displayName: 'Page',
            retentionProfile: new RetentionProfile(defaultLegalBasis: 'standard', supportsLegalHold: true, minRetentionDays: 30),
            extensions: ['preview' => true],
        );
        self::assertSame('standard', $descriptor->retentionProfile->defaultLegalBasis);
        self::assertTrue($descriptor->retentionProfile->supportsLegalHold);
        self::assertSame(30, $descriptor->retentionProfile->minRetentionDays);

        $item = new EntityAccessRequestItem($ref->type, $ref->id, 3);
        $decision = new EntityAccessDecision($item->type, $item->id, true, ['view'], 4, 'active', 'urn:flex:group:editors');
        self::assertTrue($decision->allows('view'));
        self::assertFalse($decision->allows('publish'));
        $summary = new EntitySummaryItem($ref, 'Page', null, null, '2024-02-29T12:00:00.123Z', 4, true);
        self::assertTrue($summary->redactedBadge);

        $hidden = EntityAccessDecision::hidden($item->type, $item->id);
        self::assertFalse($hidden->allows('view'));
        self::assertSame([], $hidden->allowedActions);
        self::assertNull($hidden->aclVersion);
        self::assertNull($hidden->lifecycleState);
        self::assertNull($hidden->principalGroupUrn);
    }

    public function test_ranges_compare_instants_and_include_both_endpoints(): void
    {
        $range = new DateRangeValue('2024-02-29', '2024-03-01T04:00:00+04:00');
        self::assertSame('2024-02-29T00:00:00+00:00', $range->start()->format(DATE_ATOM));
        self::assertSame('2024-03-01T04:00:00+04:00', $range->end()->format(DATE_ATOM));
        self::assertTrue($range->containsIso('2024-02-29T00:00:00Z'));
        self::assertTrue($range->containsIso('2024-03-01'));
        self::assertFalse($range->containsIso('2024-03-01T00:00:01Z'));
    }

    /** @return iterable<string, array{Closure(): object}> */
    public static function invalidDeclarations(): iterable
    {
        $ref = EntityRef::of('content.page', self::ID);
        yield 'non-canonical UUID' => [static fn (): UuidV7 => UuidV7::fromString(strtoupper(self::ID))];
        yield 'wrong UUID version' => [static fn (): UuidV7 => UuidV7::fromString(str_replace('-7000-', '-4000-', self::ID))];
        yield 'unqualified entity' => [static fn (): EntityTypeKey => EntityTypeKey::fromString('page')];
        yield 'missing legal basis' => [static fn (): RetentionProfile => new RetentionProfile('')];
        yield 'negative retention' => [static fn (): RetentionProfile => new RetentionProfile('standard', minRetentionDays: -1)];
        yield 'wrong table namespace' => [static fn (): EntityTypeDescriptor => new EntityTypeDescriptor($ref->type, 'editor', 'pages', 'Page', new RetentionProfile('standard'))];
        yield 'negative ACL floor' => [static fn (): EntityAccessRequestItem => new EntityAccessRequestItem($ref->type, $ref->id, -1)];
        yield 'duplicate actions' => [static fn (): EntityAccessDecision => new EntityAccessDecision($ref->type, $ref->id, true, ['view', 'view'], 1, null, null)];
        yield 'hidden action disclosure' => [static fn (): EntityAccessDecision => new EntityAccessDecision($ref->type, $ref->id, false, ['view'], null, null, null)];
        yield 'hidden ACL disclosure' => [static fn (): EntityAccessDecision => new EntityAccessDecision($ref->type, $ref->id, false, [], 1, null, null)];
        yield 'redaction violation' => [static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Page', 'Restricted', null, '2024-02-29T00:00:00Z', 1, true)];
        yield 'bad summary timestamp' => [static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Page', null, null, '2023-02-29T00:00:00Z', 1)];
        yield 'permission namespace mismatch' => [static fn (): PermissionDefinition => new PermissionDefinition('content.page.view', 'other', 'title', 'description', ['site'])];
        yield 'duplicate scopes' => [static fn (): PermissionDefinition => new PermissionDefinition('content.page.view', 'content', 'title', 'description', ['site', 'site'])];
        yield 'reserved role' => [static fn (): RolePresetGrant => new RolePresetGrant('super_admin', ['content.page.view'])];
        yield 'duplicate grants' => [static fn (): RolePresetGrant => new RolePresetGrant('editor', ['content.page.view', 'content.page.view'])];
        yield 'missing event version' => [static fn (): ConsumerRegistration => new ConsumerRegistration('content.index', 'content.page', 'Index')];
        yield 'unsafe handler name' => [static fn (): ConsumerRegistration => new ConsumerRegistration('content.index', 'content.page.v1', '../Index')];
        yield 'oversized batch' => [static fn (): ConsumerRegistration => new ConsumerRegistration('content.index', 'content.page.v1', 'Index', 501)];
        yield 'nonexistent leap day' => [static fn (): DateRangeValue => new DateRangeValue('2023-02-29', '2023-03-02')];
        yield 'timezone omitted' => [static fn (): DateRangeValue => new DateRangeValue('2024-03-01T01:00:00', '2024-03-02')];
        yield 'reversed interval' => [static fn (): DateRangeValue => new DateRangeValue('2024-03-01T01:00:00Z', '2024-03-01T04:00:00+04:00')];
    }

    /** @param Closure(): object $construct */
    #[DataProvider('invalidDeclarations')]
    public function test_invalid_contracts_fail_at_construction(Closure $construct): void
    {
        $this->expectException(InvalidArgumentException::class);
        $construct();
    }
}

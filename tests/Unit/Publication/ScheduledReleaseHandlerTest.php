<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\ImpactReport;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublicationManager;
use Flex\Publication\PublishRelease;
use Flex\Publication\Queries\ReadPublishedPage;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tenant\Enums\IsolationMode;

final class ScheduledReleaseHandlerTest extends TestCase
{
    public function test_unpublish_withdraws_one_document_under_a_deterministic_operation_key(): void
    {
        $ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: 'en',
            releaseNo: 2,
            baseReleaseNo: 1,
            release: 'b1',
            theme: 'custom-theme',
            documents: [
                'doc-keep' => ['en' => 1, 'ru' => 1],
                'doc-drop' => ['en' => 2],
            ],
            routes: [],
            canonicalDomain: 'example.test',
            supportedLocales: ['en', 'ru'],
        );

        $releases = self::createStub(ReleaseRepository::class);
        $releases->method('head')->willReturn(new ReleaseRef($manifest->installationId, $manifest->siteId, $manifest->releaseNo));
        $releases->method('load')->willReturn($manifest);

        $docs = new class implements DocumentRepository
        {
            public function latestPageRevisions(ExecutionContext $scope, bool $sealedOnly = false): array
            {
                return [];
            }

            public function handles(ExecutionContext $scope, array $uuids): array
            {
                return [];
            }

            public function sectionIds(ExecutionContext $scope): array
            {
                return [];
            }

            public function read(ExecutionContext $scope, RevisionKey $key): Revision
            {
                throw new \RuntimeException('Unused.');
            }

            public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
            {
                return null;
            }

            public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
            {
                return 0;
            }

            public function readMany(ExecutionContext $scope, array $revisions): array
            {
                throw new \RuntimeException('Not used.');
            }

            public function readReferences(ExecutionContext $scope, array $revisions): array
            {
                throw new \RuntimeException('Unused.');
            }
        };

        $captured = [
            'changeSet' => null,
            'sessionId' => null,
            'operationKey' => null,
        ];

        $prepare = self::createMock(PrepareRelease::class);
        $prepare->expects(self::once())->method('handle')->willReturnCallback(
            function (ExecutionContext $scope, Principal $viewer, ChangeSet $changeSet, string $sessionId) use (&$captured, $ctx, $manifest): ReleaseCandidate {
                $captured['changeSet'] = $changeSet;
                $captured['sessionId'] = $sessionId;

                return new ReleaseCandidate(
                    candidateId: 'cand-1',
                    impactRef: 'imp-1',
                    scope: $ctx,
                    ownerId: '01950000-0000-7000-8000-000000000099',
                    permissionVersion: '1',
                    release: 'b1',
                    theme: 'custom-theme',
                    baseReleaseNo: 2,
                    nextReleaseNo: 3,
                    changeSet: $changeSet,
                    manifest: $manifest,
                    impact: new ImpactReport(
                        baseGeneration: 2,
                        graphPin: str_repeat('1', 64),
                        coveredPairs: 0,
                        idxEdgeCount: 0,
                        srcEdgeCount: 0,
                        idxDigest: str_repeat('2', 64),
                        srcDigest: str_repeat('2', 64),
                        parity: 'exact',
                        sectionImpacts: [],
                        affectedPages: [],
                        exceptions: [],
                        sourceVersions: [],
                        impactHash: str_repeat('e', 64),
                    ),
                    routeMap: new RouteMap(
                        entries: [],
                        externalPathToLocale: [],
                        canonicalDomain: 'example.test',
                        domainAliases: [],
                        reservedSubtrees: [],
                        sitemap: [],
                        routesHash: str_repeat('3', 64),
                    ),
                    inputHash: str_repeat('f', 64),
                    preparedAt: new DateTimeImmutable('2026-12-31T12:00:00Z', new DateTimeZone('UTC')),
                    expiresAt: new DateTimeImmutable('2026-12-31T13:00:00Z', new DateTimeZone('UTC')),
                    sessionId: $sessionId,
                    revisionHashes: [],
                );
            },
        );

        $publish = self::createMock(PublishRelease::class);
        $publish->expects(self::once())->method('handle')->willReturnCallback(
            function (ExecutionContext $scope, Principal $viewer, PublishInput $input) use (&$captured): ReleaseReceipt {
                $captured['operationKey'] = $input->operationKey;

                return new ReleaseReceipt(
                    operationKey: $input->operationKey,
                    releaseNo: 3,
                    baseReleaseNo: 2,
                    revisions: [],
                    manifestHash: str_repeat('d', 64),
                    impactHash: str_repeat('e', 64),
                    eventId: 'ev-1',
                    replayed: false,
                );
            },
        );

        $resolvePage = (new ReflectionClass(ResolvePage::class))->newInstanceWithoutConstructor();
        $reader = (new ReflectionClass(ReadPublishedPage::class))->newInstanceWithoutConstructor();

        $manager = new PublicationManager(
            releases: $releases,
            prepare: $prepare,
            publish: $publish,
            resolvePage: $resolvePage,
            reader: $reader,
            documents: $docs,
        );
        $handler = new ScheduledReleaseHandler($manager, $docs);

        $payload = json_encode([
            'context' => $ctx->toScalarProjection(),
            'actorId' => '01950000-0000-7000-8000-000000000099',
            'documentId' => 'doc-drop',
        ], JSON_THROW_ON_ERROR);

        $delivery = new WakeupDelivery(
            request: new WakeupRequest(
                scope: new DataScope(
                    deploymentId: $ctx->installationId,
                    accountId: $ctx->tenantId,
                    workspaceId: $ctx->scope->scopeId,
                    bindingId: 'b1',
                    bindingGeneration: 1,
                    accountIncarnation: '1',
                    restoreEpoch: $ctx->restoreEpoch,
                    principalKind: 'user',
                    principalId: '01950000-0000-7000-8000-000000000099',
                ),
                kind: ScheduledReleaseHandler::KIND_UNPUBLISH,
                handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
                requestKey: 'req-1',
                fireAt: new DateTimeImmutable('2026-12-31T12:00:00Z', new DateTimeZone('UTC')),
                window: null,
                payload: new JsonDocument($payload),
            ),
            context: new TenantContext(new AccountRef($ctx->tenantId, '1', 'active', [], []), boxed: true),
            generation: 1,
            attempt: 1,
            idempotencyKey: 'idem-abc-123',
        );

        $handler->handle($delivery);

        $cs = $captured['changeSet'];
        self::assertInstanceOf(ChangeSet::class, $cs);
        self::assertSame([null, []], [$cs->theme, $cs->supportedLocales], 'The release keeps the settings of the active one.');
        self::assertSame([], $cs->revisions);
        self::assertSame(['doc-drop' => ['en' => 2]], $cs->withdrawals);
        self::assertSame('scheduler:idem-abc-123', $captured['sessionId']);
        self::assertSame('scheduler:idem-abc-123', $captured['operationKey']);
    }

    public function test_explicit_theme_change_without_new_revisions_still_publishes(): void
    {
        $ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: 'en',
            releaseNo: 2,
            baseReleaseNo: 1,
            release: 'b1',
            theme: 'old-theme',
            documents: ['home' => ['en' => 1]],
            routes: [],
            canonicalDomain: 'example.test',
            supportedLocales: ['en'],
        );
        $releases = self::createStub(ReleaseRepository::class);
        $releases->method('head')->willReturn(new ReleaseRef($manifest->installationId, $manifest->siteId, $manifest->releaseNo));
        $releases->method('load')->willReturn($manifest);
        $docs = self::createStub(DocumentRepository::class);
        $docs->method('latestPageRevisions')->willReturn(['home' => ['en' => 1]]);

        $captured = null;
        $prepare = self::createStub(PrepareRelease::class);
        $prepare->method('handle')->willReturnCallback(static function (ExecutionContext $scope, Principal $viewer, ChangeSet $cs) use (&$captured): ReleaseCandidate {
            $captured = $cs;

            return new ReleaseCandidate(
                candidateId: 'cand-1',
                impactRef: 'imp-1',
                scope: $scope,
                ownerId: $viewer->principalId(),
                permissionVersion: 'v1',
                release: 'b1',
                theme: 'new-theme',
                baseReleaseNo: 2,
                nextReleaseNo: 3,
                changeSet: $cs,
                manifest: Manifest::create($scope->installationId, $scope->scope->scopeId, 'en', 3, 2, 'b1', 'new-theme', ['home' => ['en' => 1]], []),
                impact: new ImpactReport(2, str_repeat('b', 64), 0, 0, 0, '', '', 'matched', [], [], [], [], str_repeat('c', 64)),
                routeMap: new RouteMap([], [], 'example.test', [], [], [], str_repeat('a', 64)),
                inputHash: str_repeat('d', 64),
                preparedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                expiresAt: new DateTimeImmutable('+10 minutes', new DateTimeZone('UTC')),
                sessionId: 's1',
                revisionHashes: [],
            );
        });
        $publish = self::createStub(PublishRelease::class);
        $publish->method('handle')->willReturn(new ReleaseReceipt('k', 3, 2, [], str_repeat('e', 64), str_repeat('f', 64), 'ev'));
        $manager = new PublicationManager(
            releases: $releases,
            prepare: $prepare,
            publish: $publish,
            resolvePage: (new ReflectionClass(ResolvePage::class))->newInstanceWithoutConstructor(),
            reader: (new ReflectionClass(ReadPublishedPage::class))->newInstanceWithoutConstructor(),
            documents: $docs,
        );
        $handler = new ScheduledReleaseHandler($manager, $docs);
        $delivery = new WakeupDelivery(
            request: new WakeupRequest(
                scope: new DataScope($ctx->installationId, $ctx->tenantId, $ctx->scope->scopeId, 'b1', 1, '1', $ctx->restoreEpoch, 'user', '01950000-0000-7000-8000-000000000099'),
                kind: ScheduledReleaseHandler::KIND_PUBLISH,
                handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
                requestKey: 'req-theme',
                fireAt: new DateTimeImmutable('2026-12-31T12:00:00Z', new DateTimeZone('UTC')),
                window: null,
                payload: new JsonDocument(json_encode([
                    'context' => $ctx->toScalarProjection(),
                    'actorId' => '01950000-0000-7000-8000-000000000099',
                    'theme' => 'new-theme',
                ], JSON_THROW_ON_ERROR)),
            ),
            context: new TenantContext(new AccountRef($ctx->tenantId, '1', 'active', [], []), boxed: true),
            generation: 1,
            attempt: 1,
            idempotencyKey: 'idem-theme',
        );
        $handler->handle($delivery);
        self::assertInstanceOf(ChangeSet::class, $captured);
        self::assertSame('new-theme', $captured->theme);
    }
}

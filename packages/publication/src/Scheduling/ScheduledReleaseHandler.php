<?php

declare(strict_types=1);

namespace Flex\Publication\Scheduling;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Scheduling\Contracts\DueWakeupHandler;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\PublicationManager;
use Flex\Publication\ReservedSubtreeRegistry;
use Override;
use RuntimeException;

/**
 * CoreX Scheduler `DueWakeupHandler` executing scheduled `publish_at` and `unpublish_at`
 * release transitions atomically via `PublicationManager::publishChanges()`.
 */
final readonly class ScheduledReleaseHandler implements DueWakeupHandler
{
    public const string KIND_PUBLISH = 'cms.publication.scheduled_publish';

    public const string KIND_UNPUBLISH = 'cms.publication.scheduled_unpublish';

    public const string HANDLER_VERSION = '1';

    public function __construct(
        private PublicationManager $manager,
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
        private ?ReservedSubtreeRegistry $reservedSubtrees = null,
    ) {}

    /** @return list<WakeupHandlerDefinition> */
    public static function definitions(): array
    {
        return [
            new WakeupHandlerDefinition(self::KIND_PUBLISH, self::HANDLER_VERSION, self::class),
            new WakeupHandlerDefinition(self::KIND_UNPUBLISH, self::HANDLER_VERSION, self::class),
        ];
    }

    #[Override]
    public function handle(WakeupDelivery $delivery): void
    {
        $decoded = json_decode($delivery->request->payload->canonicalJson, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Scheduled release wakeup payload must be a JSON object.');
        }

        $rawContext = $decoded['context'] ?? null;
        if (! is_array($rawContext)) {
            throw new RuntimeException('Scheduled release wakeup requires serialized ExecutionContext.');
        }
        /** @var array<string, mixed> $contextMap */
        $contextMap = [];
        foreach ($rawContext as $k => $v) {
            $contextMap[(string) $k] = $v;
        }
        $ctx = ExecutionContext::fromScalarProjection($contextMap);

        $actorId = is_string($decoded['actorId'] ?? null) ? $decoded['actorId'] : '';
        $explicitTheme = is_string($decoded['theme'] ?? null) && $decoded['theme'] !== '' ? $decoded['theme'] : null;
        $releaseId = is_string($decoded['releaseId'] ?? null) && $decoded['releaseId'] !== '' ? $decoded['releaseId'] : 'b1';

        if ($actorId === '') {
            throw new RuntimeException('Scheduled release wakeup requires actorId.');
        }

        $actor = AccessPrincipal::staff($actorId, $ctx->tenantId);

        $head = $this->releases->head($ctx);
        $currentManifest = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $docMap = $currentManifest instanceof Manifest ? $currentManifest->documents : [];
        $theme = $explicitTheme ?? ($currentManifest instanceof Manifest && $currentManifest->theme !== '' ? $currentManifest->theme : 'agency');
        $supportedLocales = $currentManifest instanceof Manifest && $currentManifest->supportedLocales !== []
            ? $currentManifest->supportedLocales
            : [$ctx->locale];

        if ($delivery->request->kind === self::KIND_UNPUBLISH) {
            $targetDocId = is_string($decoded['documentId'] ?? null) ? $decoded['documentId'] : '';
            if ($targetDocId === '' || ! isset($docMap[$targetDocId])) {
                return;
            }
            unset($docMap[$targetDocId]);
        } else {
            $latest = $this->collectLatestSealedRevisions($ctx);
            $targetDocId = is_string($decoded['documentId'] ?? null) && $decoded['documentId'] !== ''
                ? $decoded['documentId']
                : null;
            if ($targetDocId !== null) {
                if (! isset($latest[$targetDocId])) {
                    return;
                }
                $docMap[$targetDocId] = $latest[$targetDocId];
            } else {
                $docMap = $latest;
            }
        }

        if ($docMap === []) {
            return;
        }

        $changeSet = new ChangeSet(
            baseGeneration: $head->releaseNo,
            revisions: $docMap,
            snapshots: [],
            grants: [],
            theme: $theme,
            release: $releaseId,
            reservedSubtrees: $this->reservedSubtrees instanceof ReservedSubtreeRegistry ? $this->reservedSubtrees->all() : [],
            supportedLocales: $supportedLocales,
        );

        $idempotency = 'scheduler:'.$delivery->idempotencyKey;
        $this->manager->publishChanges(
            scope: $ctx,
            viewer: $actor,
            changeSet: $changeSet,
            sessionId: $idempotency,
            operationKey: $idempotency,
        );
    }

    /** @return array<string, array<string, int>> */
    private function collectLatestSealedRevisions(ExecutionContext $ctx): array
    {
        $revisions = [];
        foreach ($this->documents->pageKeys($ctx) as $key) {
            $latest = $this->documents->latestRevisionNumber($ctx, $key);
            if ($latest > 0) {
                $revisions[$key->nodeId][$key->locale] = $latest;
            }
        }

        return $revisions;
    }
}

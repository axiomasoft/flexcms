<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Scheduling;

use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Scheduling\Contracts\DueWakeupHandler;
use FlexCMS\Foundation\Scheduling\Data\WakeupDelivery;
use FlexCMS\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\PublicationManager;
use FlexCMS\Publication\ReservedSubtreeRegistry;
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
        $theme = is_string($decoded['theme'] ?? null) && $decoded['theme'] !== '' ? $decoded['theme'] : 'agency';
        $releaseId = is_string($decoded['releaseId'] ?? null) && $decoded['releaseId'] !== '' ? $decoded['releaseId'] : 'b1';

        if ($actorId === '') {
            throw new RuntimeException('Scheduled release wakeup requires actorId.');
        }

        $actor = AccessPrincipal::staff($actorId, $ctx->tenantId);

        $head = $this->releases->head($ctx);
        $currentManifest = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);
        $docMap = $currentManifest instanceof Manifest ? $currentManifest->documents : [];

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
            supportedLocales: [$ctx->locale],
        );

        $this->manager->publishChanges($ctx, $actor, $changeSet, 'scheduler:'.$delivery->idempotencyKey);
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

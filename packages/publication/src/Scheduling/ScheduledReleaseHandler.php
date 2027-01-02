<?php

declare(strict_types=1);

namespace Flex\Publication\Scheduling;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Scheduling\Contracts\DueWakeupHandler;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Internal\DocumentNames;
use Flex\Publication\PublicationManager;
use Override;
use RuntimeException;

/**
 * Flex Scheduler `DueWakeupHandler` executing scheduled `publish_at` and `unpublish_at`
 * release transitions atomically via `PublicationManager::publishChanges()`.
 */
final readonly class ScheduledReleaseHandler implements DueWakeupHandler
{
    public const string KIND_PUBLISH = 'cms.publication.scheduled_publish';

    public const string KIND_UNPUBLISH = 'cms.publication.scheduled_unpublish';

    public const string HANDLER_VERSION = '1';

    public function __construct(
        private PublicationManager $manager,
        private DocumentRepository $documents,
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

        if ($actorId === '') {
            throw new RuntimeException('Scheduled release wakeup requires actorId.');
        }

        AccessPrincipal::staff($actorId, $ctx->tenantId);

        // The release settings are read when the job runs. A theme change made after planning is kept.
        $active = $this->manager->loadManifest($ctx);
        $published = $active instanceof Manifest ? $active->documents : [];
        $documentId = $this->text($decoded, 'documentId');
        $theme = $this->text($decoded, 'theme');
        $releaseId = $this->text($decoded, 'releaseId');

        $revisions = $withdrawals = [];
        if ($delivery->request->kind === self::KIND_UNPUBLISH) {
            if ($documentId !== null) {
                $activeKey = DocumentNames::map($this->documents, $ctx, $published, [$documentId])[$documentId] ?? $documentId;
                $withdrawals = array_intersect_key($published, [$activeKey => true]);
            }
        } else {
            $latest = $this->documents->latestPageRevisions($ctx, sealedOnly: true);
            $publishedByHandle = DocumentNames::align($this->documents, $ctx, $latest, $published);
            $activeKeys = DocumentNames::map($this->documents, $ctx, $published, array_map(strval(...), array_keys($latest)));
            $targetHandle = $documentId === null
                ? null
                : (DocumentNames::map($this->documents, $ctx, $latest, [$documentId])[$documentId] ?? $documentId);
            foreach ($targetHandle === null ? $latest : array_intersect_key($latest, [$targetHandle => true]) as $handle => $locales) {
                $handleKey = (string) $handle;
                if (array_diff_assoc($locales, $publishedByHandle[$handleKey] ?? []) !== []) {
                    $revisions[$activeKeys[$handleKey] ?? $handleKey] = $locales;
                }
            }
        }
        $settingsChanged = $active instanceof Manifest
            && (($theme !== null && $theme !== $active->theme) || ($releaseId !== null && $releaseId !== $active->release));
        // A repeated delivery finds its change already published.
        if ($revisions === [] && $withdrawals === [] && ! $settingsChanged) {
            return;
        }

        $idempotency = 'scheduler:'.$delivery->idempotencyKey;
        $this->manager->publishChanges(
            scope: $ctx,
            viewer: AccessPrincipal::staff($actorId, $ctx->tenantId),
            changeSet: new ChangeSet(
                $active?->releaseNo,
                $revisions,
                theme: $theme,
                release: $releaseId,
                withdrawals: $withdrawals,
            ),
            sessionId: $idempotency,
            operationKey: $idempotency,
        );
    }

    /** @param array<mixed> $payload */
    private function text(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}

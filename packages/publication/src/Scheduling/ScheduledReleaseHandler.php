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
use Flex\Publication\PublicationManager;
use Illuminate\Support\Str;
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
        if ($documentId !== null && ! isset($published[$documentId]) && Str::isUuid($documentId)) {
            $documentId = $this->documents->handles($ctx, [$documentId])[$documentId] ?? $documentId;
        }

        $revisions = $withdrawals = [];
        if ($delivery->request->kind === self::KIND_UNPUBLISH) {
            $withdrawals = array_intersect_key($published, [$documentId ?? '' => true]);
        } else {
            $latest = $this->documents->latestPageRevisions($ctx, sealedOnly: true);
            $revisions = array_filter(
                $documentId === null ? $latest : array_intersect_key($latest, [$documentId => true]),
                static fn (array $locales, string $id): bool => array_diff_assoc($locales, $published[$id] ?? []) !== [],
                ARRAY_FILTER_USE_BOTH,
            );
        }
        // A repeated delivery finds its change already published.
        if ($revisions === [] && $withdrawals === []) {
            return;
        }

        $idempotency = 'scheduler:'.$delivery->idempotencyKey;
        $this->manager->publishChanges(
            scope: $ctx,
            viewer: AccessPrincipal::staff($actorId, $ctx->tenantId),
            changeSet: new ChangeSet(
                $active?->releaseNo,
                $revisions,
                theme: $this->text($decoded, 'theme'),
                release: $this->text($decoded, 'releaseId'),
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

<?php

declare(strict_types=1);

namespace Flex\Publication\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Contracts\WakeupReader;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\CancelResult;
use Flex\Foundation\Scheduling\Data\ScheduledWakeup;
use Flex\Foundation\Scheduling\Data\ScheduleResult;
use Flex\Foundation\Scheduling\Data\WakeupIdentity;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Publication\Exceptions\PublicationException;

/**
 * High-level planner scheduling `publish_at` and `unpublish_at` release wakeups
 * on top of `Flex\Foundation\Scheduling\Contracts\WakeupScheduler` (zero cron polling tables in Publication).
 */
final readonly class ScheduledReleasePlanner
{
    public function __construct(
        private WakeupScheduler $scheduler,
        private ?DataScopeFactory $scopeFactory = null,
        private ?TenantContextResolver $tenantContexts = null,
        private ?WakeupReader $reader = null,
    ) {}

    public function schedulePublish(
        ExecutionContext $ctx,
        ?DataScope $dataScope,
        DateTimeImmutable $publishAt,
        string $actorId,
        ?string $theme = null,
        ?string $releaseId = null,
        ?string $documentId = null,
    ): ScheduleResult {
        $resolvedScope = $this->resolveDataScope($dataScope);
        $utc = $publishAt->setTimezone(new DateTimeZone('UTC'));
        $requestKey = $this->buildRequestKey('pub', $ctx->installationId, $ctx->scope->scopeId, $documentId, $utc);
        $payload = new JsonDocument(json_encode([
            'context' => $ctx->toScalarProjection(),
            'actorId' => $actorId,
            'theme' => $theme,
            'releaseId' => $releaseId,
            'documentId' => $documentId,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->scheduler->schedule(new WakeupRequest(
            scope: $resolvedScope,
            kind: ScheduledReleaseHandler::KIND_PUBLISH,
            handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
            requestKey: $requestKey,
            fireAt: $utc,
            window: null,
            payload: $payload,
        ));
    }

    public function scheduleUnpublish(
        ExecutionContext $ctx,
        ?DataScope $dataScope,
        string $documentId,
        DateTimeImmutable $unpublishAt,
        string $actorId,
        ?string $theme = null,
        ?string $releaseId = null,
    ): ScheduleResult {
        $resolvedScope = $this->resolveDataScope($dataScope);
        $utc = $unpublishAt->setTimezone(new DateTimeZone('UTC'));
        $requestKey = $this->buildRequestKey('unpub', $ctx->installationId, $ctx->scope->scopeId, $documentId, $utc);
        $payload = new JsonDocument(json_encode([
            'context' => $ctx->toScalarProjection(),
            'actorId' => $actorId,
            'theme' => $theme,
            'releaseId' => $releaseId,
            'documentId' => $documentId,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->scheduler->schedule(new WakeupRequest(
            scope: $resolvedScope,
            kind: ScheduledReleaseHandler::KIND_UNPUBLISH,
            handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
            requestKey: $requestKey,
            fireAt: $utc,
            window: null,
            payload: $payload,
        ));
    }

    public function cancel(?DataScope $dataScope, string $kind, string $requestKey): CancelResult
    {
        return $this->scheduler->cancel($this->resolveDataScope($dataScope), new WakeupIdentity($kind, $requestKey));
    }

    /**
     * Lists pending/retry-scheduled release publish & unpublish jobs for the given site context.
     *
     * @return list<ScheduledWakeup>
     */
    public function listScheduled(ExecutionContext $ctx, ?DataScope $dataScope = null, int $limit = 100): array
    {
        if (! $this->reader instanceof WakeupReader) {
            throw new PublicationException('scheduler_reader_unavailable', 503, 'WakeupReader is required to list scheduled releases.');
        }

        $resolvedScope = $this->resolveDataScope($dataScope);
        $items = $this->reader->listPending(
            scope: $resolvedScope,
            kinds: [ScheduledReleaseHandler::KIND_PUBLISH, ScheduledReleaseHandler::KIND_UNPUBLISH],
            limit: $limit,
        );

        $filtered = [];
        foreach ($items as $item) {
            $context = $item->payload['context'] ?? null;
            if (! is_array($context)) {
                continue;
            }
            if (($context['installationId'] ?? null) === $ctx->installationId
                && ($context['scopeId'] ?? null) === $ctx->scope->scopeId) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    private function resolveDataScope(?DataScope $dataScope): DataScope
    {
        if ($dataScope instanceof DataScope) {
            return $dataScope;
        }
        if (! $this->scopeFactory instanceof DataScopeFactory || ! $this->tenantContexts instanceof TenantContextResolver) {
            throw new PublicationException('scheduler_scope_unavailable', 503, 'DataScopeFactory and TenantContextResolver are required when DataScope is omitted.');
        }

        return $this->scopeFactory->forCurrentPrincipal($this->tenantContexts->current());
    }

    private function buildRequestKey(string $prefix, string $installationId, string $siteId, ?string $documentId, DateTimeImmutable $utc): string
    {
        $digest = hash('sha256', json_encode([
            $prefix,
            $installationId,
            $siteId,
            $documentId === null ? 'site' : 'doc',
            $documentId ?? '',
            $utc->format('Y-m-d\TH:i:s.u\Z'),
        ], JSON_THROW_ON_ERROR));

        return "{$prefix}:{$digest}";
    }
}

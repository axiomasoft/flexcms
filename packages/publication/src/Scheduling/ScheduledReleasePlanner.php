<?php

declare(strict_types=1);

namespace Flex\Publication\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\CancelResult;
use Flex\Foundation\Scheduling\Data\ScheduleResult;
use Flex\Foundation\Scheduling\Data\WakeupIdentity;
use Flex\Foundation\Scheduling\Data\WakeupRequest;

/**
 * High-level planner scheduling `publish_at` and `unpublish_at` release wakeups
 * on top of `Flex\Foundation\Scheduling\Contracts\WakeupScheduler` (zero cron polling tables in Publication).
 */
final readonly class ScheduledReleasePlanner
{
    public function __construct(
        private WakeupScheduler $scheduler,
    ) {}

    public function schedulePublish(
        ExecutionContext $ctx,
        DataScope $dataScope,
        DateTimeImmutable $publishAt,
        string $actorId,
        string $theme = 'agency',
        string $releaseId = 'b1',
        ?string $documentId = null,
    ): ScheduleResult {
        $utc = $publishAt->setTimezone(new DateTimeZone('UTC'));
        $requestKey = $this->buildRequestKey('pub', $ctx->scope->scopeId, $documentId, $utc);
        $payload = new JsonDocument(json_encode([
            'context' => $ctx->toScalarProjection(),
            'actorId' => $actorId,
            'theme' => $theme,
            'releaseId' => $releaseId,
            'documentId' => $documentId,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->scheduler->schedule(new WakeupRequest(
            scope: $dataScope,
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
        DataScope $dataScope,
        string $documentId,
        DateTimeImmutable $unpublishAt,
        string $actorId,
        string $theme = 'agency',
        string $releaseId = 'b1',
    ): ScheduleResult {
        $utc = $unpublishAt->setTimezone(new DateTimeZone('UTC'));
        $requestKey = $this->buildRequestKey('unpub', $ctx->scope->scopeId, $documentId, $utc);
        $payload = new JsonDocument(json_encode([
            'context' => $ctx->toScalarProjection(),
            'actorId' => $actorId,
            'theme' => $theme,
            'releaseId' => $releaseId,
            'documentId' => $documentId,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->scheduler->schedule(new WakeupRequest(
            scope: $dataScope,
            kind: ScheduledReleaseHandler::KIND_UNPUBLISH,
            handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
            requestKey: $requestKey,
            fireAt: $utc,
            window: null,
            payload: $payload,
        ));
    }

    public function cancel(DataScope $dataScope, string $kind, string $requestKey): CancelResult
    {
        return $this->scheduler->cancel($dataScope, new WakeupIdentity($kind, $requestKey));
    }

    private function buildRequestKey(string $prefix, string $siteId, ?string $documentId, DateTimeImmutable $utc): string
    {
        $target = $documentId ?? 'all';

        return substr(sprintf('%s:%s:%s:%s', $prefix, $siteId, $target, $utc->format('YmdHis')), 0, 128);
    }
}

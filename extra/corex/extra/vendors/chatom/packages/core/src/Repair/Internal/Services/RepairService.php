<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Audit\AuditIntents;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\Services\AuditIdFactory;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use Packman\Attributes\Internal;
use Throwable;

/**
 * REC-DRY-RUN / REC-PROJ-REBUILD. Dry-run leaves projections unchanged and records a separate local audit intent.
 * Scan is write-free. Apply needs the manifest digest. Both dry-run and apply refuse an empty id
 * range (`empty_range`): a repair covers an explicit, finite set of ids.
 */
#[Internal]
final readonly class RepairService
{
    /** Most ids one scan page carries; a larger limit is cut to it. */
    public const int SCAN_LIMIT_CAP = 500;

    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private ProjectionRepairRegistry $rebuilders,
        private AuditIntents $audits,
        private Signals $signals,
        private AuditIdFactory $auditIds,
    ) {}

    public function dryRun(RepairScope $scope): RepairManifest
    {
        $space = $this->spaces->get($scope->spaceId);
        $rebuilder = $this->rebuilder($scope->projection);
        $manifest = $this->inspect($space, $scope, $rebuilder);

        if ($scope->canonicalIds() === []) {
            return $this->refuse($scope, $manifest, 'empty_range');
        }

        if ($manifest->drifted > 0) {
            $this->signals->drift($scope->projection);
        }

        $this->audit($scope, $manifest, RepairOutcome::DryRun);

        return $manifest;
    }

    /**
     * REC-SCAN: one bounded, write-free page of the ids a projection covers, inspected like a dry-run so the operator
     * gets a manifest and digest to apply from. It never refuses a space it merely lists, and records no audit row:
     * a scan writes nothing. A rebuilder that cannot enumerate is an error, not an empty page.
     */
    public function scan(RepairScope $scope, int $limit, ?string $cursor): RepairManifest
    {
        $rebuilder = $this->rebuilder($scope->projection);

        if (! $rebuilder instanceof EnumeratesProjectionTargets) {
            throw new RepairRefusedException(
                ErrorCode::RepairScanUnsupported->value,
                ErrorCode::RepairScanUnsupported->category(),
                'projection_not_enumerable',
                ['projection' => $scope->projection->value],
            );
        }

        $space = $this->spaces->get($scope->spaceId);
        $limit = max(1, min($limit, self::SCAN_LIMIT_CAP));
        $page = $rebuilder->scan($space, $scope, $limit, $cursor);
        $found = new RepairScope(spaceId: $scope->spaceId, projection: $scope->projection, ids: $page->ids, actor: $scope->actor);
        $manifest = $this->inspect($space, $found, $rebuilder);

        if ($manifest->drifted > 0) {
            $this->signals->drift($scope->projection);
        }
        $this->observeRepair($scope, 'inspect', 'unchanged', 'scan', 'repair-scan:'.$scope->spaceId);

        return new RepairManifest(
            projection: $manifest->projection,
            spaceId: $manifest->spaceId,
            ids: $manifest->ids,
            count: $manifest->count,
            drifted: $manifest->drifted,
            digest: $manifest->digest,
            outcome: RepairOutcome::DryRun,
            checkpoint: $manifest->checkpoint,
            reason: $manifest->reason,
            extra: [...$manifest->extra, 'scan' => [
                'limit' => $limit,
                'next_cursor' => $page->nextCursor,
                'high_water' => $page->highWater,
            ]],
        );
    }

    public function apply(RepairScope $scope): RepairManifest
    {
        $space = $this->spaces->get($scope->spaceId);
        $rebuilder = $this->rebuilder($scope->projection);
        $preview = $this->inspect($space, $scope, $rebuilder);

        if (! $rebuilder->rebuildable()) {
            return $this->refuse($scope, $preview, 'verify_only');
        }

        if ($scope->ids === []) {
            return $this->refuse($scope, $preview, 'empty_range');
        }

        if ($scope->expectedDigest === null) {
            return $this->refuse($scope, $preview, 'digest_required');
        }

        if ($scope->expectedDigest !== $preview->digest) {
            return $this->refuse($scope, $preview, 'digest_mismatch');
        }

        if ($scope->checkpoint !== null && ! in_array($scope->checkpoint, $scope->canonicalIds(), true)) {
            return $this->refuse($scope, $preview, 'unknown_checkpoint');
        }

        if ($preview->reason === 'wrong_space') {
            return $this->refuse($scope, $preview, 'wrong_space');
        }

        $checkpoint = $preview->checkpoint;
        $applied = 0;

        try {
            foreach ($preview->ids as $id) {
                $auditId = $this->auditIds->generate();
                $occurredAt = new DateTimeImmutable;
                $this->transactions->run($space->spaceId(), function () use ($space, $rebuilder, $id, $scope, $preview, $auditId, $occurredAt): void {
                    $rebuilder->applyOne($space, $id);
                    $this->audit($scope, new RepairManifest($preview->projection, $preview->spaceId, [$id], 1,
                        $preview->drifted, $preview->digest, RepairOutcome::Applied, checkpoint: $id),
                        RepairOutcome::Applied, $auditId, $occurredAt);
                });
                $checkpoint = $id;
                $applied++;
            }
        } catch (Throwable $exception) {
            $manifest = new RepairManifest(
                projection: $scope->projection,
                spaceId: $space->getId(),
                ids: $preview->ids,
                count: $preview->count,
                drifted: $preview->drifted,
                digest: $preview->digest,
                outcome: RepairOutcome::Refused,
                checkpoint: $checkpoint,
                reason: $exception instanceof RepairRefusedException ? $exception->getMessage() : 'apply_failed',
                extra: ['applied' => $applied],
            );
            $this->audit($scope, $manifest, RepairOutcome::Refused);

            if (! $exception instanceof RepairRefusedException) {
                throw $exception;
            }

            return $manifest;
        }

        return new RepairManifest(
            projection: $scope->projection,
            spaceId: $space->getId(),
            ids: $preview->ids,
            count: $preview->count,
            drifted: $preview->drifted,
            digest: $preview->digest,
            outcome: RepairOutcome::Applied,
            checkpoint: $checkpoint,
            extra: ['applied' => $applied],
        );
    }

    private function inspect(Space $space, RepairScope $scope, ProjectionRebuilder $rebuilder): RepairManifest
    {
        if ($space->getId() !== $scope->spaceId) {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        return $rebuilder->inspect($space, $scope);
    }

    private function rebuilder(Projection $projection): ProjectionRebuilder
    {
        $rebuilder = $this->rebuilders->get($projection);

        if ($rebuilder instanceof ProjectionRebuilder) {
            return $rebuilder;
        }

        return new VerifyOnlyRebuilder($projection);
    }

    private function refuse(RepairScope $scope, RepairManifest $preview, string $reason): RepairManifest
    {
        $manifest = new RepairManifest(
            projection: $preview->projection,
            spaceId: $preview->spaceId,
            ids: $preview->ids,
            count: $preview->count,
            drifted: $preview->drifted,
            digest: $preview->digest,
            outcome: RepairOutcome::Refused,
            checkpoint: $preview->checkpoint,
            reason: $reason,
        );
        $this->audit($scope, $manifest, RepairOutcome::Refused);

        return $manifest;
    }

    private function audit(RepairScope $scope, RepairManifest $manifest, RepairOutcome $outcome, ?AuditId $auditId = null, ?DateTimeImmutable $occurredAt = null): void
    {
        $auditId ??= $this->auditIds->generate();
        $correlation = $auditId->value;
        $intent = new AuditIntent(
            id: $auditId,
            space: SpaceId::from($scope->spaceId),
            action: AuditAction::Repair,
            actor: $scope->actor,
            target: [
                'projection' => $manifest->projection->value,
                'space' => $manifest->spaceId,
                'range_digest' => $manifest->digest,
                'checkpoint' => $manifest->checkpoint ?? '',
                'reason_code' => $manifest->reason ?? $outcome->value,
                'count' => (string) $manifest->count,
            ],
            outcome: $outcome->value,
            occurredAt: $occurredAt ?? new DateTimeImmutable,
            correlationId: $correlation,
        );

        if ($this->transactions->connection($intent->space)->transactionLevel() > 0) {
            $this->audits->record($intent);
        } else {
            $this->transactions->run($intent->space, fn (): AuditId => $this->audits->record($intent));
        }
        $this->signals->corr($correlation, 'repair.'.$outcome->value);
        [$phase, $metricOutcome] = match ($outcome) {
            RepairOutcome::Applied, RepairOutcome::Delivered => ['apply', 'created'],
            RepairOutcome::Refused => ['inspect', 'rejected'],
            default => ['inspect', 'unchanged'],
        };
        $this->observeRepair($scope, $phase, $metricOutcome, $outcome->value, $correlation);
    }

    private function observeRepair(RepairScope $scope, string $phase, string $outcome, string $receipt, string $correlation): void
    {
        $this->signals->operation(
            id: 'repair:'.$scope->projection->value,
            correlation: $correlation,
            space: $scope->spaceId,
            operation: 'repair',
            plugin: 'core',
            actorKind: $scope->actor->type,
            phase: $phase,
            outcome: $outcome,
            duration: 0,
            retry: 0,
            receipt: $receipt,
            protected: in_array($scope->actor->type, ['user', 'member'], true) ? ['user' => $scope->actor->id] : [],
        );
    }
}

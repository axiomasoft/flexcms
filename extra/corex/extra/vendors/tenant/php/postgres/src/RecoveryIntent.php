<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Postgres\Enums\RecoveryKind;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;

/** V1 plans operator steps only. Target route comes from the owning catalog. */
#[Api(since: '1.0')]
final readonly class RecoveryIntent
{
    public function __construct(public RecoveryKind $kind, public ExportRef $archiveRef, public string $archiveHash, public string $targetResourceRef, public string $targetIncarnation, public string $targetClusterId, public string $targetDatabase, public string $purpose)
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $archiveHash) !== 1 || ! PostgresIdentifier::isValid($targetDatabase)) {
            throw new InvalidArgumentException('Invalid recovery intent.');
        }
        foreach ([$targetResourceRef, $targetIncarnation, $targetClusterId, $purpose] as $ref) {
            CanonicalIntent::reference($ref);
        }
    }

    public function digest(): string
    {
        return CanonicalIntent::digest(['schemaVersion' => 1, 'operationKind' => $this->kind->value, 'archiveRef' => ['exportId' => $this->archiveRef->exportId, 'operation' => get_object_vars($this->archiveRef->operation)], 'archiveHash' => $this->archiveHash, 'targetResourceRef' => $this->targetResourceRef, 'targetIncarnation' => $this->targetIncarnation, 'targetClusterId' => $this->targetClusterId, 'targetDatabase' => $this->targetDatabase, 'purpose' => $this->purpose]);
    }
}

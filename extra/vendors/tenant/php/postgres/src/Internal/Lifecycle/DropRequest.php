<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Packman\Attributes\Internal;
use Tenant\Postgres\OperationKey;

/** Inputs of one unactivated-drop compensation, resolved from the resource row before any fence is taken. */
#[Internal]
final readonly class DropRequest
{
    public function __construct(
        public string $resourceRef,
        public string $incarnation,
        public OperationKey $claimKey,
        public string $databaseName,
        public string $clusterId,
        public ?string $expectedOid,
        public string $keyHash,
        public string $initialGeneration,
    ) {}
}

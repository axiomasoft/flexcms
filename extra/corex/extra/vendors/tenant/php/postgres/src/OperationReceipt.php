<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Packman\Attributes\Api;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;

#[Api(since: '1.0')]
final readonly class OperationReceipt
{
    public function __construct(
        public string $operationId,
        public string $intentDigest,
        public string $resourceRef,
        public string $incarnation,
        public int $attemptGeneration,
        public OperationStatus $status,
        public int $receiptVersion,
        public ObservedEffect $observedEffect,
        public bool $cancellationRequested = false,
        public ?OperationKey $key = null,
        public ?ExportRef $exportRef = null,
    ) {}
}

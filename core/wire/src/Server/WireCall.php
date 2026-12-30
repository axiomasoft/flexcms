<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\WireOperation;
use LogicException;
use stdClass;

final readonly class WireCall
{
    public function __construct(
        public WireOperation $operation,
        public string $operationId,
        public ?string $idempotencyKey,
        public WireContext $context,
        public JcsDigest $inputHash,
        public int $admittedBudgetMs,
        public WireDeadlineBudget $deadline,
        public string $traceparent,
        public string $signatureHmacSha256,
        private string $canonicalPayload,
    ) {}

    public function payload(): stdClass
    {
        $value = json_decode($this->canonicalPayload, flags: JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new LogicException('Verified Wire payload must be an object.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function envelope(): array
    {
        return [
            'envelope_kind' => 'request',
            'operation_id' => $this->operationId,
            'operation_name' => $this->operation->name,
            'idempotency_key' => $this->idempotencyKey,
            'context' => $this->context->claims(),
            'input_hash' => $this->inputHash->value,
            'deadline_remaining_ms' => $this->admittedBudgetMs,
            'traceparent' => $this->traceparent,
            'signature_hmac_sha256' => $this->signatureHmacSha256,
            'payload' => $this->payload(),
        ];
    }
}

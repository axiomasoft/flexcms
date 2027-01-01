<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Data;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Enums\OperationAudience;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Enums\InputEnvelope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Immutable runtime projection of one compiled declaration. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class Operation
{
    /**
     * @param  class-string<OperationHandler>  $handler
     * @param  array<string, list<string>>  $inputRules
     * @param  array<string, int>|null  $cost  Canonical compiled recipe or null for the default cost.
     */
    public function __construct(
        public string $module,
        public string $id,
        public string $version,
        public string $method,
        public string $path,
        public string $ability,
        public string $handler,
        public JsonDocument $requestSchema,
        public JsonDocument $responseSchema,
        public array $inputRules,
        public int $successStatus,
        public OperationMode $mode = OperationMode::Query,
        /** @var list<string> */
        public array $requiredScopes = [],
        public IdempotencyRequirement $idempotency = IdempotencyRequirement::Forbidden,
        /** @var list<string>|null */
        public ?array $readFields = null,
        /** @var list<string>|null */
        public ?array $writeFields = null,
        /** JSON value captured at the integration boundary. */
        public ?JsonDocument $pagination = null,
        /** @var list<string> */
        public array $capabilities = [],
        /** @var array<string, scalar|null>|null */
        public ?array $deprecation = null,
        public string $contractHash = '',
        public ?string $effectMode = null,
        public bool $executionSupported = true,
        public ?array $cost = null,
        public InputEnvelope $inputEnvelope = InputEnvelope::JsonObject,
        public OperationAudience $audience = OperationAudience::Admin,
        public bool $mcp = false,
        public string $mcpCategory = 'read',
        public string $description = '',
        public bool $readOnlyHint = true,
        public bool $destructiveHint = false,
        public bool $idempotentHint = true,
        public bool $openWorldHint = false,
        public bool $requiresElicitation = false,
        public ?int $defaultTimeoutMs = null,
        public ?int $idempotencyRetentionSeconds = null,
    ) {}

    /** Stable owner reference used in versioned capability declarations. */
    public function versionedId(): string
    {
        return $this->version.':'.$this->id;
    }
}

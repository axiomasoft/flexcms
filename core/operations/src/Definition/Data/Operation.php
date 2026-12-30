<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Data;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Invocation\Contracts\OperationHandler;
use FlexCMS\Operations\Definition\Enums\OperationAudience;
use FlexCMS\Operations\Definition\Enums\OperationMode;
use FlexCMS\Operations\Idempotency\Enums\IdempotencyRequirement;
use FlexCMS\Operations\Invocation\Enums\InputEnvelope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Immutable runtime projection of one compiled declaration. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class Operation
{
    /**
     * @param  class-string<OperationHandler>  $handler
     * @param  array<string, list<string>>  $inputRules
     * @param  array<string, int>|null  $cost  Canonical compiled recipe or null for legacy defaults.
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
    ) {}

}

<?php

declare(strict_types=1);

namespace Flex\Forms\Data;

/**
 * Parameters for creating a new form definition in one site scope.
 */
final readonly class NewForm
{
    /**
     * @param  array<string, mixed>  $schemaJson
     * @param  array<string, mixed>  $notifyConfig
     */
    public function __construct(
        public string $handle,
        public string $title,
        public array $schemaJson,
        public int $retentionDays = 90,
        public array $notifyConfig = [],
        public ?string $webhookEvent = null,
        public bool $isActive = true,
        public ?string $id = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Data;

final readonly class FormDefinition
{
    /**
     * @param  array<string, mixed>  $schemaJson
     * @param  array<string, mixed>  $notifyConfig
     */
    public function __construct(
        public string $id,
        public string $installationId,
        public string $siteId,
        public string $handle,
        public string $title,
        public array $schemaJson,
        public int $retentionDays = 90,
        public array $notifyConfig = [],
        public ?string $webhookEvent = null,
        public bool $isActive = true,
        public int $version = 1,
    ) {}
}

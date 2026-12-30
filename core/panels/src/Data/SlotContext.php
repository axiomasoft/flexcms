<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use FlexCMS\Foundation\Context\ExecutionContext;

final readonly class SlotContext
{
    /**
     * @param  array<string, mixed>  $hostData
     */
    public function __construct(
        public string $slotId,
        public string $entityType,
        public string $entityId,
        public ExecutionContext $executionContext,
        public ?string $hostConnection = null,
        public ?string $locale = null,
        public ?int $draftRevision = null,
        public array $hostData = [],
    ) {}
}

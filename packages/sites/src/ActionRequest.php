<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

final readonly class ActionRequest
{
    public function __construct(
        public string $resource,
        public string $action,
        public array $fields,
        public ?string $record = null,
    ) {}
}

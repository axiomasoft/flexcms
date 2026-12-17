<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class StageResult
{
    public function __construct(
        public bool $succeeded,
        public int $exitCode,
        public string $operationId,
        public string $treeDir,
        public string $configPath,
        public ?string $stage1CommitToken,
        public string $sanitizedOutput,
        public ?string $errorCode = null,
    ) {}
}

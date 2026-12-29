<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * Replaces the handler of a core stage. For tests of chatom itself only: it is never read from config,
 * it disables the definitions cache while non-empty, and a replacement that targets no core stage is a
 * compile error.
 */
#[Internal]
final class UnsafePipelineOverrides
{
    /** @var array<string, class-string<Stage>> */
    private array $replacements = [];

    /** @param  class-string<Stage>  $handler */
    public function unsafeReplace(string $operation, string $coreStage, string $handler): self
    {
        $this->replacements["{$operation}:{$coreStage}"] = $handler;

        return $this;
    }

    /** @return array<string, class-string<Stage>> */
    public function replacements(): array
    {
        ksort($this->replacements);

        return $this->replacements;
    }
}

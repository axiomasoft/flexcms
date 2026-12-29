<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * A stage broke the runtime contract of the pipeline (changed the target, left a transaction open, wrote a
 * fact twice, replaced the command outside Prepare/Validate). A programming error of the stage's author;
 * inside the transaction it rolls the operation back like any other throw.
 */
#[Api(since: '1.0')]
final class PipelineViolationException extends ChatomException
{
    public static function because(string $operation, string $stage, string $rule): self
    {
        return new self(
            ErrorCode::PipelineViolation->value,
            ErrorCode::PipelineViolation->category(),
            "Stage [{$stage}] of operation [{$operation}] {$rule}.",
            ['operation' => $operation, 'stage' => $stage],
        );
    }
}

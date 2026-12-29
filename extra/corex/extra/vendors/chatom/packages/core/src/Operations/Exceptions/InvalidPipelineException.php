<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Errors\Internal\CompileErrorMessage;
use Packman\Attributes\Api;

/**
 * The stage graph cannot be compiled. Thrown at boot (or chatom:optimize) with every problem at once, never
 * during a request.
 */
#[Api(since: '1.0')]
final class InvalidPipelineException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidPipeline->value, ErrorCode::InvalidPipeline->category(), $message, $context);
    }

    /** @var list<string> */
    private array $problems = [];

    /** @param  non-empty-list<string>  $problems */
    public static function fromProblems(array $problems): self
    {
        $problems = array_values(array_unique($problems));
        sort($problems);
        $exception = new self(
            ErrorCode::InvalidPipeline->value,
            ErrorCode::InvalidPipeline->category(),
            CompileErrorMessage::format(
                'Invalid operation pipeline',
                $problems,
                'Fix the operation or stage named on each line; `php artisan chatom:pipelines <operation>` prints the compiled order.',
                'invalid-pipeline',
            ),
            ['problems' => count($problems)],
        );
        $exception->problems = $problems;

        return $exception;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}

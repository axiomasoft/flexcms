<?php

declare(strict_types=1);

namespace Chatom\Schema\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Errors\Internal\CompileErrorMessage;
use Packman\Attributes\Api;

/**
 * Schema components and spaces cannot be compiled together. Thrown at boot (or chatom:optimize) with every problem
 * at once, never during a request or a migration.
 */
#[Api(since: '1.0')]
final class InvalidSchemaException extends ChatomException
{
    /** @var list<string> */
    private array $problems = [];

    /** @param  non-empty-list<string>  $problems */
    public static function fromProblems(array $problems): self
    {
        $problems = array_values(array_unique($problems));
        sort($problems);
        $exception = new self(
            ErrorCode::InvalidSchema->value,
            ErrorCode::InvalidSchema->category(),
            CompileErrorMessage::format(
                'Invalid chatom schema',
                $problems,
                'Fix the component or space declaration named on each line, then run `php artisan chatom:schema:doctor`.',
                'invalid-schema',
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

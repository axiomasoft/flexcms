<?php

declare(strict_types=1);

namespace Chatom\Configuration\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Errors\Internal\CompileErrorMessage;
use Packman\Attributes\Api;

/**
 * Raised when configuration cannot be compiled into a runtime snapshot: unknown
 * core keys, missing FQCNs, invalid SQL identifiers, duplicate space ids, or a
 * malformed pipeline/model/strategy map. Compilation never opens a database.
 *
 * @phpstan-consistent-constructor
 */
#[Api(since: '1.0')]
class InvalidConfigurationException extends ChatomException
{
    /** @var list<string> */
    private array $problems = [];

    /**
     * One exception for a whole compilation: every "<key.path>: <problem>" line, sorted by path.
     *
     * @param  non-empty-list<string>  $problems
     */
    public static function fromProblems(array $problems): static
    {
        $count = count($problems);
        $e = new static(
            ErrorCode::InvalidConfiguration->value,
            ErrorCode::InvalidConfiguration->category(),
            CompileErrorMessage::format(
                'Invalid chatom configuration',
                $problems,
                'Fix each listed key in config/chatom.php or in the package config it names; if definitions are cached, run `php artisan chatom:optimize` again.',
                'invalid-configuration',
            ),
            ['problems' => $count],
        );
        $e->problems = $problems;

        return $e;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::InvalidConfiguration->value, ErrorCode::InvalidConfiguration->category(), $message, $context);
    }
}

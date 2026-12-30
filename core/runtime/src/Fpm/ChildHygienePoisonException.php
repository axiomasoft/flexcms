<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Fpm;

use RuntimeException;
use Throwable;

/**
 * Raised when a reused PHP-FPM child fails exit hygiene checks and must be
 * physically terminated via ProcessBoundary::stop() before serving another request.
 */
final class ChildHygienePoisonException extends RuntimeException
{
    public const int POISON_EXIT = 70;

    /** @var list<string> */
    public readonly array $violations;

    /**
     * @param  list<string>  $violations
     */
    public function __construct(string $message, array $violations = [], ?Throwable $previous = null)
    {
        $this->violations = $violations;
        parent::__construct($message, self::POISON_EXIT, $previous);
    }
}

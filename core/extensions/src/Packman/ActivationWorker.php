<?php

declare(strict_types=1);

namespace Flex\Extensions\Packman;

use Closure;
use Fiber;
use Flex\Extensions\Exceptions\ExtensionException;

/** Restricts the lifecycle enable gate to the synchronous execution of one admitted lease. */
final class ActivationWorker
{
    private ?string $subjectId = null;

    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    private ?Fiber $fiber = null;

    /** @param Closure(): void $enable */
    public function run(string $subjectId, Closure $enable): void
    {
        if ($subjectId === '' || $this->subjectId !== null) {
            throw new ExtensionException('handler', 403);
        }

        $this->subjectId = $subjectId;
        $this->fiber = Fiber::getCurrent();
        try {
            $enable();
        } finally {
            $this->subjectId = null;
            $this->fiber = null;
        }
    }

    public function owns(string $subjectId): bool
    {
        return $subjectId === $this->subjectId && $this->fiber === Fiber::getCurrent();
    }
}

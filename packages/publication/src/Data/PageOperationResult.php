<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Operations\Invocation\Data\LocalReadResult;

/**
 * Strongly typed result returned by ResolvePage::executeOperation().
 */
final readonly class PageOperationResult
{
    public function __construct(
        public LocalReadResult $read,
        public ?PageView $view = null,
    ) {}

    public function status(): int
    {
        return $this->view instanceof PageView ? $this->view->status : $this->read->status;
    }
}

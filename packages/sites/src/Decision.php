<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

final readonly class Decision
{
    /** @param list<string> $permittedFields */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public array $permittedFields,
        public string $policyVersion,
    ) {}

    public function enforce(): void
    {
        if (! $this->allowed) {
            throw new Denied($this->reason, $this->reason === 'hidden' ? 404 : 403);
        }
    }
}

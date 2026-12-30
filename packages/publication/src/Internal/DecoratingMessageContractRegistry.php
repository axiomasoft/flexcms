<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Data\MessageContract;

/**
 * Decorating registry that appends a package MessageContract without mutating the inner registry.
 */
final readonly class DecoratingMessageContractRegistry implements MessageContractRegistry
{
    public function __construct(
        private MessageContractRegistry $inner,
        private MessageContract $contract,
    ) {}

    public function has(string $name, int $version): bool
    {
        return ($name === $this->contract->name && $version === $this->contract->version)
            || $this->inner->has($name, $version);
    }

    public function get(string $name, int $version): MessageContract
    {
        if ($name === $this->contract->name && $version === $this->contract->version) {
            return $this->contract;
        }

        return $this->inner->get($name, $version);
    }

    public function all(): array
    {
        $contracts = [...$this->inner->all(), $this->contract];
        usort($contracts, static fn (MessageContract $a, MessageContract $b): int => strcmp($a->id(), $b->id()));

        return $contracts;
    }
}

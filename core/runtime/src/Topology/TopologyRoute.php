<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Topology;

use FlexCMS\Runtime\Apps\AppDescriptor;
use InvalidArgumentException;

/**
 * Validated operation route target: strictly `local` or `wire:<appSlug>` (K04).
 */
final readonly class TopologyRoute
{
    private function __construct(
        public string $raw,
        public bool $isLocal,
        public ?string $targetAppSlug,
    ) {}

    public static function local(): self
    {
        return new self('local', true, null);
    }

    public static function parse(string $target): self
    {
        if ($target === 'local') {
            return self::local();
        }

        if (str_starts_with($target, 'wire:')) {
            $slug = substr($target, 5);
            if (preg_match(AppDescriptor::SLUG_PATTERN, $slug) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid wire route target "%s": expected wire:<appSlug> matching DNS/wire-safe pattern (not UUID).',
                    $target,
                ));
            }

            return new self($target, false, $slug);
        }

        throw new InvalidArgumentException(sprintf(
            'Invalid topology route target "%s": expected "local" or "wire:<appSlug>".',
            $target,
        ));
    }
}

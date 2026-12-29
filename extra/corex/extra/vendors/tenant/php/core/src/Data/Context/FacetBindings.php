<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use Packman\Attributes\Api;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Internal\Validation\ArraySnapshot;

#[Api(since: '1.0')]
final readonly class FacetBindings
{
    /** @var array<string, FacetAccess> */
    private array $facets;

    /** @param array<string, FacetAccess> $facets */
    public function __construct(array $facets)
    {
        $this->facets = self::snapshot($facets);
    }

    /**
     * @param  array<mixed>  $facets
     * @return array<string, FacetAccess>
     */
    private static function snapshot(array $facets): array
    {
        $snapshot = [];
        foreach (ArraySnapshot::copy($facets) as $key => $facet) {
            if (! is_string($key) || ! $facet instanceof FacetAccess) {
                throw new InvalidArgumentException('Facet bindings must map string keys to FacetAccess instances');
            }
            $snapshot[$key] = $facet;
        }

        return $snapshot;
    }

    public function has(CapabilityId $id): bool
    {
        return isset($this->facets[$id->id]);
    }

    public function get(CapabilityId $id): ?FacetAccess
    {
        return $this->facets[$id->id] ?? null;
    }

    public function require(CapabilityId $id): FacetAccess
    {
        return $this->facets[$id->id] ?? throw new OutOfBoundsException('Unsupported capability');
    }

    public function __serialize(): array
    {
        throw new LogicException('Facet bindings are process local');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Process-local value cannot be unserialized');
    }
}

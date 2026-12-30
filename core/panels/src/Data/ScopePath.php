<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use FlexCMS\Foundation\Context\ExecutionContext;
use InvalidArgumentException;

final readonly class ScopePath
{
    /**
     * @param  non-empty-list<ScopeRef>  $segments
     */
    public function __construct(
        public array $segments,
    ) {
        self::assertNonEmptyList($segments);
    }

    /**
     * @param  array<mixed>  $segments
     */
    private static function assertNonEmptyList(array $segments): void
    {
        if (! array_is_list($segments) || $segments === []) {
            throw new InvalidArgumentException('ScopePath requires a non-empty list of ScopeRef segments.');
        }
    }

    public function root(): ScopeRef
    {
        return $this->segments[0];
    }

    public function leaf(): ScopeRef
    {
        return $this->segments[count($this->segments) - 1];
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string, 3: ?string}>
     */
    public function toCascadeChain(): array
    {
        return array_map(
            static fn (ScopeRef $ref): array => $ref->toCascadeTuple(),
            $this->segments,
        );
    }

    public static function fromExecutionContext(ExecutionContext $context): self
    {
        return new self([
            ScopeRef::global(),
            ScopeRef::tenant($context->tenantId),
            ScopeRef::scoped($context->scope->scopeType, $context->tenantId, $context->scope->scopeId),
        ]);
    }
}

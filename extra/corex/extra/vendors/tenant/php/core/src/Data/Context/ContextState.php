<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use Packman\Attributes\Api;
use Tenant\Enums\ContextKind;
use Tenant\Internal\Validation\Validate;

#[Api(since: '1.0')]
final readonly class ContextState
{
    private function __construct(public ContextKind $kind, public ?IsolationContext $context = null) {}

    /** Compare published values across runtime decorators, including routing and extension revisions. */
    public function equals(self $other): bool
    {
        if ($this->kind !== $other->kind) {
            return false;
        }
        $a = $this->context;
        $b = $other->context;
        if ($a === $b) {
            return true;
        }

        return $a !== null && $b !== null
            && $a->mode === $b->mode
            && $a->identity->namespace === $b->identity->namespace
            && $a->identity->id === $b->identity->id
            && $a->profile->id === $b->profile->id
            && $a->profile->version === $b->profile->version
            && $a->binding->resourceRef === $b->binding->resourceRef
            && $a->binding->incarnation === $b->binding->incarnation
            && $a->binding->routeRevision === $b->binding->routeRevision
            && Validate::sameExtensions($a->extensions, $b->extensions);
    }

    public static function missing(): self
    {
        /** @var ?self $missing */
        static $missing = null;

        return $missing ??= new self(ContextKind::Missing);
    }

    public static function central(): self
    {
        /** @var ?self $central */
        static $central = null;

        return $central ??= new self(ContextKind::Central);
    }

    public static function active(IsolationContext $context): self
    {
        return new self(ContextKind::Active, $context);
    }
}

<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use Packman\Attributes\Api;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Internal\Validation\Validate;

#[Api(since: '1.0')]
final readonly class Selection
{
    /** @param list<ExtensionRef> $extensions */
    private function __construct(public IsolationMode $mode, public ?IsolationIdentity $identity, public ProfileRef $expectedProfile, public array $extensions, public ?BindingExpectation $expectedBinding) {}

    /** @param list<ExtensionRef> $extensions */
    public static function tenant(IsolationIdentity $identity, ProfileRef $profile, array $extensions = [], ?BindingExpectation $binding = null): self
    {
        return self::make(IsolationMode::Tenant, $identity, $profile, $extensions, $binding);
    }

    /** @param list<ExtensionRef> $extensions */
    public static function single(IsolationIdentity $identity, array $extensions = [], ?BindingExpectation $binding = null): self
    {
        return self::make(IsolationMode::Single, $identity, ProfileRef::single(), $extensions, $binding);
    }

    public static function central(ProfileRef $profile): self
    {
        return new self(IsolationMode::Central, null, $profile, [], null);
    }

    /** @param list<ExtensionRef> $extensions */
    private static function make(IsolationMode $mode, IsolationIdentity $identity, ProfileRef $profile, array $extensions, ?BindingExpectation $binding): self
    {
        return new self($mode, $identity, $profile, Validate::extensions($extensions), $binding);
    }
}

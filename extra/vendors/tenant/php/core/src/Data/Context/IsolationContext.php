<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Internal\Validation\Validate;

#[Api(since: '1.0')]
final readonly class IsolationContext
{
    /** @var list<ExtensionRef> */
    public array $extensions;

    /** @param list<ExtensionRef> $extensions */
    public function __construct(public IsolationMode $mode, public IsolationIdentity $identity, public ProfileRef $profile, public BindingExpectation $binding, array $extensions = [])
    {
        if ($mode === IsolationMode::Central) {
            throw new InvalidArgumentException('Invalid context');
        }
        $this->extensions = Validate::extensions($extensions);
    }
}

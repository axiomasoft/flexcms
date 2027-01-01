<?php

declare(strict_types=1);

namespace Flex\Content\Data;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/** Resolution is repeated for each Livewire action so a stale component cannot choose its site. */
final readonly class EditorContext
{
    public function __construct(public ExecutionContext $scope, public Principal $viewer) {}
}

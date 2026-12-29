<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateDirectSupported implements Stage
{
    public function __construct(private DirectChannels $direct, private SpaceRegistry $spaces) {}

    public function handle(OperationContext $context): void
    {
        $this->direct->assertSupported($this->spaces->get($context->space()->value));
    }
}

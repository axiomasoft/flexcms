<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ResolveNode implements Stage
{
    public function __construct(private NodeActions $nodes) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $context->put($this->nodes->resolve(messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space));
    }
}

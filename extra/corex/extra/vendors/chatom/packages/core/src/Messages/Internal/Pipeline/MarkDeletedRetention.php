<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Operations\Internal\Services\ReceiptRetention;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MarkDeletedRetention implements Stage
{
    public function __construct(private ReceiptRetention $retention, private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof DeleteMessageInput);

        if ($input->scope === DeleteScope::SelfOnly) {
            return;
        }
        $this->retention->mark(space: $this->spaces->get($context->space()), resourceType: 'message', resourceId: $input->messageId, retention: 'resource_deleted');
    }
}

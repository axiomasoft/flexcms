<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ResolveEditDocument implements Stage
{
    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput);
        $document = $input->content ?? MessageDocument::fromPlainText($input->body);
        $context->replaceCommand($input->normalized($document, $input->body));
    }
}

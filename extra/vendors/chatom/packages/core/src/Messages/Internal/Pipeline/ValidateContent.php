<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateContent implements Stage
{
    private DocumentValidator $validator;

    private PlainTextRenderer $renderer;

    public function __construct(
        private MessageLimits $limits,
        private SpaceRegistry $spaces,
        ?DocumentValidator $validator = null,
        ?PlainTextRenderer $renderer = null,
        ?NodeRegistry $nodes = null,
    ) {
        $this->validator = $validator ?? new DocumentValidator(limits: $limits, nodes: $nodes);
        $this->renderer = $renderer ?? new PlainTextRenderer;
    }

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $document = $data->content;
        assert($document instanceof MessageDocument);

        $spaceId = $data->space ?? $context->space()->value;
        $fingerprint = [$document, $data->body, $data->hasContributions(), $spaceId];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        $limits = $this->limits->forSpace($this->spaces->get($spaceId));
        $this->validator->validate(document: $document, limits: $limits);

        $body = $this->renderer->render(document: $document);

        if ($body === '' && $document->isEmpty() && ! $data->hasContributions()) {
            throw new MessageRejectedException(reason: RejectionCode::EmptyMessage);
        }

        if ($data->body !== $body) {
            $context->replaceCommand($data->with(body: $body, content: $document));
        }

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, [$document, $body, $data->hasContributions(), $spaceId]);
        }
    }
}

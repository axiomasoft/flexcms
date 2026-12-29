<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\ContentFilterSettings;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateEdit implements Stage
{
    public function __construct(
        private DocumentValidator $validator,
        private PlainTextRenderer $renderer,
        private MessageLimits $limits,
        private SpaceRegistry $spaces,
        private ContentFilterSettings $filters,
    ) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput);

        if ($input->expectedRevision === null) {
            throw MessageTransitionException::fromOutcome(outcome: MessageTransitionCode::InvalidIntent->value, message: 'Message edit requires expected revision.');
        }
        $document = $input->content;
        assert($document instanceof MessageDocument);

        $spaceId = $input->space ?? $context->space()->value;
        $fingerprint = [$document, $input->stored, $input->body, $input->attributes, $input->extraData, $input->expectedRevision, $spaceId];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        $space = $this->spaces->get($spaceId);
        $limits = $this->limits->forSpace($space);
        $document = $this->validator->validateEdit(document: $document, stored: $input->stored, limits: $limits);
        $body = $this->renderer->render(document: $document);
        if ($limits->exceedsLength(mb_strlen($body))) {
            throw new MessageRejectedException(reason: RejectionCode::MessageTooLong);
        }
        $this->enforceContentFilters(body: $body, filters: $this->filters->forSpace($space));
        $attributes = ['content' => $document->toArray(), 'body' => $body, 'edited_at' => now()];

        if ($input->extraData !== null) {
            $attributes['extra_data'] = $input->extraData;
        }
        $normalized = $input->normalized($document, $body, $attributes);
        $context->replaceCommand($normalized);

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, [$document, $normalized->stored, $body, $normalized->attributes, $normalized->extraData, $normalized->expectedRevision, $spaceId]);
        }
    }

    private function enforceContentFilters(string $body, ContentFilterSettings $filters): void
    {
        $blocklist = $filters->blocklist;

        if ($blocklist === []) {
            return;
        }

        $haystack = mb_strtolower($body);

        foreach ($blocklist as $term) {
            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                throw new MessageRejectedException(reason: RejectionCode::BlockedContent);
            }
        }
    }
}

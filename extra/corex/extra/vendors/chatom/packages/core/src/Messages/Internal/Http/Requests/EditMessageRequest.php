<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Requests;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Internal\Requests\Concerns\ReadsExpectedRevision;
use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Packman\Attributes\Internal;

/**
 * Validates a message-edit payload and maps it to the EditMessageInput command.
 *
 * Content is edited the same two ways a send accepts it: a structured `content`
 * document (the canonical JSON body, re-validated deeply by MessageService::edit)
 * or a plain `body` string (plain-text shorthand, wrapped into a
 * single-paragraph document). At least one of `content` or `body` must be present.
 */
#[Internal]
final class EditMessageRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;
    use ValidatesDocumentSize;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'content' => ['required_without:body', 'nullable', 'array', $this->contentSizeRule()],
            'body' => ['required_without:content', 'nullable', 'string', $this->bodySizeRule()],
            'extra_data' => ['sometimes', 'nullable', 'array', BoundedJsonPayload::rule(), BoundedJsonPayload::rejectReservedKeys()],
            'revision' => ['required', 'integer', 'min:1'],
        ];
    }

    public function toData(): EditMessageInput
    {
        /** @var array<string, mixed>|null $extra */
        $extra = $this->validated('extra_data');

        return new EditMessageInput(
            body: $this->plainBody(),
            content: $this->contentDocument(),
            extraData: $extra,
            expectedRevision: $this->expectedRevision(),
        );
    }

    /**
     * The canonical document for this edit: the structured `content` payload when
     * present, or a single-paragraph wrapper around the plain `body` string
     * (back-compat). Deep re-validation and `body` re-derivation are
     * MessageService::edit()'s job — here the envelope is only structurally coerced.
     */
    private function contentDocument(): MessageDocument
    {
        $content = $this->validated('content');

        if (is_array($content) && $content !== []) {
            /** @var array<string, mixed> $content */
            return MessageDocument::fromArray($content);
        }

        return MessageDocument::fromPlainText($this->plainBody());
    }

    /**
     * The plain-string body as sent, or an empty string when the caller sent only
     * a structured document. The authoritative `body` is re-derived from the doc
     * by MessageService::edit(); this is only the back-compat wrap source.
     */
    private function plainBody(): string
    {
        $body = $this->validated('body');

        return is_string($body) ? $body : '';
    }
}

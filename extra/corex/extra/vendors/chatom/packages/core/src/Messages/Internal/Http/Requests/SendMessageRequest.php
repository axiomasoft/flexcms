<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Requests;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Messages\Enums\MessageType;
use Chatom\Plugins\Internal\PluginContributions;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;

/**
 * Validates a send-message payload before it reaches MessageController. The
 * channel and the sender are resolved from the route and the request attribute,
 * not the body — the body only carries message content.
 *
 * Content is sent one of two ways: a structured `content` document (the
 * canonical JSON body, validated deeply by the ValidateContent pipe) or a plain
 * `body` string (plain-text shorthand, wrapped into a single-paragraph document). At
 * least one content channel — content, body or a registered contribution — must be present.
 */
#[Internal]
final class SendMessageRequest extends ChatomFormRequest
{
    use ValidatesDocumentSize;

    /**
     * Files in the body need a provider of message files: without one the `attachments` capability is absent, which is
     * its own error, not an unknown field.
     */
    protected function prepareForValidation(): void
    {
        $files = $this->input('attachments');

        if ($files !== null && $files !== [] && resolve(PluginContributions::class)->messageFileSource() === null) {
            throw new CapabilityAbsentException(Capability::Attachments, CapabilityState::Absent);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $keys = [];
        $contributed = [];
        foreach (resolve(PluginContributions::class)->messageContributors() as $contribution) {
            $keys[] = $contribution->contentKey();
            $contributed = array_merge($contributed, $contribution->sendRules());
        }

        return array_merge([
            'content' => ['required_without_all:'.implode(',', ['body', ...$keys]), 'nullable', 'array', $this->contentSizeRule()],
            'body' => ['required_without_all:'.implode(',', ['content', ...$keys]), 'nullable', 'string', $this->bodySizeRule()],
            'type' => ['sometimes', Rule::in([MessageType::Regular->value])],
            'reply_to_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'client_message_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'silent' => ['sometimes', 'boolean'],
            'extra_data' => ['sometimes', 'array', BoundedJsonPayload::rule(), BoundedJsonPayload::rejectReservedKeys()],
        ], $contributed);
    }

    /**
     * The canonical document hydrated from the structured `content` payload, or
     * null when the caller sent only a plain `body` (the pipeline wraps that into
     * a single-paragraph document). Deep validation is the ValidateContent pipe's
     * job — here the envelope is only structurally coerced.
     */
    public function contentDocument(): ?MessageDocument
    {
        $content = $this->validated('content');

        if (! is_array($content) || $content === []) {
            return null;
        }

        /** @var array<string, mixed> $content */
        return MessageDocument::fromArray($content);
    }

    /** @return array<string,list<object>> */
    public function contributionPayloads(): array
    {
        $payloads = [];
        foreach (resolve(PluginContributions::class)->messageContributors() as $contribution) {
            $payloads[$contribution->key()] = $contribution->fromValidated($this->validated());
        }

        return $payloads;
    }

    /**
     * @return array<string, mixed>
     */
    public function extraDataPayload(): array
    {
        /** @var array<string, mixed> $extra */
        $extra = $this->validated('extra_data', []);

        return $extra;
    }
}

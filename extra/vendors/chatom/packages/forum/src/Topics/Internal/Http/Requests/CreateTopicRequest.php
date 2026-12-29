<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Requests;

use Chatom\Configuration\ChatomOptions;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;

/**
 * Validates the open-a-topic payload before it reaches ForumTopicController. The
 * author is resolved from the request attribute (the chatom.actor provider), not
 * the body — the body carries only the topic title, its first post content and the
 * forum mode. The slug is DERIVED from the title server-side, never accepted from
 * the client.
 *
 * The first post content mirrors a message send: a structured `content` document
 * OR a plain `body` string; at least one must be present so the topic is never
 * opened empty.
 */
#[Internal]
final class CreateTopicRequest extends ChatomFormRequest
{
    private const int DEFAULT_MAX_CONTENT_BYTES = 65_536;

    private const int MAX_CATEGORY_LENGTH = 128;

    private const int MAX_TAGS = 50;

    private const int MAX_TAG_LENGTH = 128;

    private const int MAX_IDEMPOTENCY_KEY_BYTES = 128;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required_without:body', 'nullable', 'array', $this->contentSizeRule()],
            'body' => ['required_without:content', 'nullable', 'string', $this->bodySizeRule()],
            'forum_mode' => ['sometimes', 'nullable', 'string', Rule::in($this->allowedModes())],
            'category' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_CATEGORY_LENGTH],
            'tags' => ['sometimes', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'max:'.self::MAX_TAG_LENGTH],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rawKey = $this->header('X-Idempotency-Key');

            if (is_string($rawKey) && strlen($rawKey) > self::MAX_IDEMPOTENCY_KEY_BYTES) {
                $validator->errors()->add(
                    'X-Idempotency-Key',
                    'The X-Idempotency-Key header may not exceed '.self::MAX_IDEMPOTENCY_KEY_BYTES.' bytes.',
                );
            }
        });
    }

    /**
     * The placement category slug, or null when the topic is opened at the root. The
     * category is the SECURITY/visibility boundary; existence and the category↔tag
     * rules are enforced by the create-topic operation, not here.
     */
    public function categorySlug(): ?string
    {
        $category = $this->validated('category');

        return is_string($category) && $category !== '' ? $category : null;
    }

    /**
     * The requested tag slugs to apply. Existence, the restricted-tag grant and the
     * category rules are enforced by the create-topic operation. Tags never change visibility.
     *
     * @return array<int, string>
     */
    public function tagSlugs(): array
    {
        $tags = $this->validated('tags');

        if (! is_array($tags)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $tag): string => is_string($tag) ? $tag : '', $tags),
            static fn (string $tag): bool => $tag !== '',
        ));
    }

    public function title(): string
    {
        return StoredValue::string($this->validated('title'));
    }

    public function body(): string
    {
        $body = $this->validated('body');

        return is_string($body) ? $body : '';
    }

    /**
     * The canonical first-post document hydrated from the structured `content`
     * payload, or null when the caller sent only a plain `body`.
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

    /**
     * The client's idempotency key (the X-Idempotency-Key header), or null when absent: a retry with the same key
     * replays the topic the first call opened instead of opening a second one.
     */
    public function idempotencyKey(): ?string
    {
        $key = $this->header('X-Idempotency-Key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    public function forumMode(): string
    {
        $mode = $this->validated('forum_mode');

        return is_string($mode) && $mode !== '' ? $mode : $this->defaultMode();
    }

    /**
     * Reject oversized structured documents at the HTTP edge before entering the topic transaction.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function contentSizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $bounds = $this->messageSizeBounds();

            if ($bounds['unbounded'] || ! is_array($value)) {
                return;
            }

            $encoded = json_encode($value);

            if ($encoded === false) {
                $fail('The message content must be valid JSON.');

                return;
            }

            if (strlen($encoded) > $bounds['maxContentBytes']) {
                $fail("The message content may not exceed {$bounds['maxContentBytes']} bytes.");
            }
        };
    }

    /**
     * Reject oversized plain-text bodies at the HTTP edge before entering the topic transaction.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function bodySizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $bounds = $this->messageSizeBounds();

            if ($bounds['unbounded'] || ! is_string($value)) {
                return;
            }

            if (strlen($value) > $bounds['maxContentBytes']) {
                $fail("The message body may not exceed {$bounds['maxContentBytes']} bytes.");
            }
        };
    }

    /**
     * @return array{maxContentBytes: int, unbounded: bool}
     */
    private function messageSizeBounds(): array
    {
        $options = resolve(ChatomOptions::class);
        $messages = $options->raw['messages'] ?? null;

        if (! is_array($messages)) {
            return ['maxContentBytes' => self::DEFAULT_MAX_CONTENT_BYTES, 'unbounded' => false];
        }

        $maxContentBytes = is_int($messages['max_content_bytes'] ?? null)
            ? $messages['max_content_bytes']
            : self::DEFAULT_MAX_CONTENT_BYTES;
        $unbounded = ($messages['unsafe_unbounded'] ?? false) === true;

        return ['maxContentBytes' => $maxContentBytes, 'unbounded' => $unbounded];
    }

    /**
     * @return array<int, string>
     */
    private function allowedModes(): array
    {
        /** @var array<int, string> $modes */
        $modes = resolve(ForumSettings::class)->forumModes;

        return $modes;
    }

    private function defaultMode(): string
    {
        return resolve(ForumSettings::class)->forumMode;
    }
}

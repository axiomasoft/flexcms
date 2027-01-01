<?php

declare(strict_types=1);

namespace Flex\Content\Data;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;

/** A validated initial draft and the stable identity used on retries. */
final readonly class PageCreation
{
    private function __construct(
        public DocumentKey $key,
        public PageBody $body,
        public string $operationKey,
        public string $inputHash,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(ExecutionContext $scope, array $payload, PageMetadataInput $validator): self
    {
        foreach (array_keys($payload) as $field) {
            if (! in_array($field, ['operationKey', 'locale', 'title', 'slug', 'description', 'index'], true)) {
                throw new ContentException('unknown_field', 422, 'Unknown creation field.');
            }
        }
        $operationKey = $payload['operationKey'] ?? null;
        if (! is_string($operationKey) || trim($operationKey) === '' || strlen($operationKey) > 128) {
            throw new ContentException('invalid_operation_key', 422, 'A repeat key of 1..128 bytes is required.');
        }
        $locale = $payload['locale'] ?? $scope->locale;
        if (! is_string($locale)) {
            throw new ContentException('invalid_locale', 422, 'Language must be a string.');
        }
        $nodeId = 'page-'.hash('sha256', $scope->installationId.'/'.$scope->scope->scopeId.'/'.$operationKey);
        $key = new DocumentKey($scope, $nodeId, $locale);
        $metadata = $validator->validate([
            'slug' => $payload['slug'] ?? null,
            'seo' => ['title' => $payload['title'] ?? null, 'description' => $payload['description'] ?? '', 'index' => $payload['index'] ?? false],
        ]);
        $body = PageBody::fromArray([
            'slug' => $metadata['slug'],
            'seo' => $metadata['seo'],
            'slots' => ['main' => []],
        ]);
        if (! is_string($body->seo['title'] ?? null) || trim($body->seo['title']) === '') {
            throw new ContentException('invalid_title', 422, 'Page title is required.');
        }
        $hash = hash('sha256', json_encode([$locale, $body->slug, $body->seo], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return new self($key, $body, $operationKey, $hash);
    }
}

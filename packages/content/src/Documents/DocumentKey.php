<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\ExecutionContext;

final readonly class DocumentKey
{
    public function __construct(
        public ExecutionContext $scope,
        public string $nodeId,
        public string $locale,
    ) {
        if ($nodeId === '' || strlen($nodeId) > 96 || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $nodeId) !== 1) {
            throw new ContentException('invalid_node_id', 422, "Invalid nodeId '{$nodeId}'.");
        }
        if ($locale === '' || strlen($locale) > 16 || preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $locale) !== 1) {
            throw new ContentException('invalid_locale', 422, "Invalid locale '{$locale}'.");
        }
    }

    public function equals(self $other): bool
    {
        return $this->nodeId === $other->nodeId
            && $this->locale === $other->locale
            && $this->scope->equals($other->scope);
    }

    public function storageKey(): string
    {
        return "{$this->scope->installationId}/{$this->scope->scope->scopeId}/{$this->nodeId}/{$this->locale}";
    }

    /** @return array{installation_id: string, site_id: string, node_id: string, locale: string} */
    public function columns(): array
    {
        return [
            'installation_id' => $this->scope->installationId,
            'site_id' => $this->scope->scope->scopeId,
            'node_id' => $this->nodeId,
            'locale' => $this->locale,
        ];
    }
}

<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\ExecutionContext;

final readonly class DraftDocument
{
    public function __construct(
        public int $format,
        public int $schemaVersion,
        public NodeKind $kind,
        public DocumentKey $key,
        public int $version,
        public ?int $baseRevision,
        public PageBody|SectionBody|MenuBody|GlobalBody $body,
    ) {
        if ($format !== 1) {
            throw new ContentException('unsupported_format', 422, "Unsupported document format {$format}.");
        }
        if ($schemaVersion < 1) {
            throw new ContentException('invalid_schema_version', 422, 'Document schemaVersion must be >= 1.');
        }
        if ($version < 0) {
            throw new ContentException('invalid_draft_version', 422, 'Draft version must be >= 0.');
        }
        if ($kind === NodeKind::Page && ! $body instanceof PageBody) {
            throw new ContentException('body_kind_mismatch', 422, 'Page node requires PageBody.');
        }
        if ($kind === NodeKind::Section && ! $body instanceof SectionBody) {
            throw new ContentException('body_kind_mismatch', 422, 'Section node requires SectionBody.');
        }
        if ($kind === NodeKind::Global && ! $body instanceof GlobalBody && ! $body instanceof SectionBody) {
            throw new ContentException('body_kind_mismatch', 422, 'Global node requires GlobalBody or SectionBody.');
        }
        if ($kind === NodeKind::Menu && ! $body instanceof MenuBody) {
            throw new ContentException('body_kind_mismatch', 422, 'Menu node requires MenuBody.');
        }
    }

    public function withBody(PageBody|SectionBody|MenuBody|GlobalBody $body, ?int $version = null): self
    {
        return new self(
            format: $this->format,
            schemaVersion: $this->schemaVersion,
            kind: $this->kind,
            key: $this->key,
            version: $version ?? $this->version,
            baseRevision: $this->baseRevision,
            body: $body,
        );
    }

    /**
     * Decodes a persisted/fixture document array strictly within the trusted ExecutionContext.
     * Any conflicting siteId in JSON is rejected immediately (never switches scope).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromEnvelopeArray(
        ExecutionContext $scope,
        NodeKind $kind,
        array $data,
        int $version,
        ?int $baseRevision = null,
        ?string $expectedSiteAlias = null,
    ): self {
        $format = $data['format'] ?? null;
        $schemaVersion = $data['schemaVersion'] ?? null;
        $nodeId = $data['nodeId'] ?? null;
        $locale = $data['locale'] ?? null;

        if (! is_int($format) || ! is_int($schemaVersion) || ! is_string($nodeId) || ! is_string($locale)) {
            throw new ContentException('invalid_document_envelope', 422, 'Document envelope requires format, schemaVersion, nodeId, locale.');
        }

        if (array_key_exists('siteId', $data)) {
            $docSiteId = $data['siteId'];
            if (! is_string($docSiteId)) {
                throw new ContentException('invalid_site_id', 422, 'Document siteId must be a string.');
            }
            $matchesScope = $docSiteId === $scope->scope->scopeId || ($expectedSiteAlias !== null && $docSiteId === $expectedSiteAlias);
            if (! $matchesScope) {
                throw new ContentException('site_mismatch', 404, 'Document siteId does not match current ExecutionContext.');
            }
        }

        $body = match ($kind) {
            NodeKind::Page => PageBody::fromArray($data),
            NodeKind::Section => SectionBody::fromArray($data),
            NodeKind::Global => GlobalBody::fromArray($data),
            NodeKind::Menu => MenuBody::fromArray($data),
        };

        return new self(
            format: $format,
            schemaVersion: $schemaVersion,
            kind: $kind,
            key: new DocumentKey($scope, $nodeId, $locale),
            version: $version,
            baseRevision: $baseRevision,
            body: $body,
        );
    }

    /**
     * Serializes the document envelope for storage in JSONB and canonical hashing.
     *
     * @return array<string, mixed>
     */
    public function toEnvelopeArray(?string $revisionLabel = null): array
    {
        $envelope = [
            'format' => $this->format,
            'schemaVersion' => $this->schemaVersion,
            'siteId' => $this->key->scope->scope->scopeId,
            'nodeId' => $this->key->nodeId,
            'locale' => $this->key->locale,
        ];
        if ($revisionLabel !== null) {
            $envelope['revision'] = $revisionLabel;
        }

        return array_merge($envelope, $this->body->toArray());
    }

    public function canonicalJson(?string $revisionLabel = null): string
    {
        return json_encode(
            $this->toEnvelopeArray($revisionLabel),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public function canonicalHash(?string $revisionLabel = null): string
    {
        return hash('sha256', $this->canonicalJson($revisionLabel));
    }
}

<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

/**
 * Clean-slate v2 draft patch DTO for SaveDraft::saveDocument() (K07 CAS + replay memory).
 *
 * Unknown fields already present in the stored document JSONB are preserved verbatim.
 * Explicit null values in $patch are stored as JSON null; keys listed in $resetFields
 * are removed (reset) to distinguish reset from explicit null.
 */
final readonly class DocumentDraftPatch
{
    /**
     * @param  array<string, mixed>  $patch
     * @param  list<string>  $resetFields
     */
    public function __construct(
        public string $documentId,
        public string $locale,
        public int $expectedVersion,
        public string $operationKey,
        public array $patch,
        public array $resetFields = [],
        public ?int $baseRevision = null,
    ) {}

    public function inputHash(): string
    {
        $canonical = [
            'baseRevision' => $this->baseRevision,
            'documentId' => strtolower($this->documentId),
            'expectedVersion' => $this->expectedVersion,
            'locale' => $this->locale,
            'operationKey' => $this->operationKey,
            'patch' => self::normalizeKeys($this->patch),
            'resetFields' => $this->resetFields,
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function normalizeKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalizeKeys($item), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::normalizeKeys($v);
        }

        return $out;
    }
}

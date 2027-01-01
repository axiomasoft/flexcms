<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\DraftDocument;
use Flex\Content\Exceptions\ContentException;

/**
 * Validated, typed command payload accepted by SaveDraft::handle().
 * Bound to nodeId, locale, expectedVersion, schemaRef, operationKey, and canonical inputHash.
 */
final readonly class DraftPatch
{
    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  bool  $externalInput  Set only by the HTTP adapter; creation IDs are request aliases.
     */
    public function __construct(
        public string $nodeId,
        public string $locale,
        public int $expectedVersion,
        public string $schemaRef,
        public string $operationKey,
        public array $operations,
        public ?int $baseRevision = null,
        public ?string $inputHash = null,
        public bool $externalInput = false,
        public ?string $expectedDocumentId = null,
    ) {
        if ($nodeId === '' || strlen($nodeId) > 96) {
            throw new ContentException('invalid_node_id', 422, 'DraftPatch requires valid nodeId.');
        }
        if ($locale === '' || strlen($locale) > 16) {
            throw new ContentException('invalid_locale', 422, 'DraftPatch requires valid locale.');
        }
        if ($expectedVersion < 0) {
            throw new ContentException('invalid_expected_version', 422, 'expectedVersion must be >= 0.');
        }
        if ($schemaRef === '') {
            throw new ContentException('invalid_schema_ref', 422, 'schemaRef is required.');
        }
        if ($operationKey === '' || strlen($operationKey) > 128) {
            throw new ContentException('invalid_operation_key', 422, 'operationKey must be 1..128 characters.');
        }
    }

    /** Keep the validated route key when the draft envelope uses another name for the same document. */
    public function forEditorNode(string $nodeId, string $documentId): self
    {
        if ($nodeId === '' || strlen($nodeId) > 96 || $this->externalInput || $this->inputHash !== null) {
            throw new ContentException('invalid_node_id', 422, 'Invalid editor draft target.');
        }

        return \clone($this, ['nodeId' => $nodeId, 'expectedDocumentId' => $documentId]);
    }

    /**
     * Always computes the canonical SHA-256 input hash on the server over the full normalized intent,
     * including initialDocument when creating a draft. If an untrusted inputHash was supplied and
     * does not match the server-computed hash, rejects with 409 idempotency_conflict.
     */
    public function canonicalInputHash(?DraftDocument $initialDocument = null): string
    {
        $computed = $this->computeServerInputHash($initialDocument);
        if ($this->inputHash !== null && ! hash_equals($computed, $this->inputHash)) {
            throw new ContentException(
                'idempotency_conflict',
                409,
                'Supplied inputHash does not match server-computed canonical input hash.',
                [['field' => 'inputHash', 'code' => 'idempotency_conflict']],
            );
        }

        return $computed;
    }

    public function computeServerInputHash(?DraftDocument $initialDocument = null): string
    {
        $payload = [
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'expectedVersion' => $this->expectedVersion,
            'baseRevision' => $this->baseRevision,
            'schemaRef' => $this->schemaRef,
            'operations' => $this->operations,
        ];
        if ($this->externalInput) {
            $payload['externalInput'] = true;
        }
        if ($initialDocument instanceof DraftDocument) {
            $payload['initialDocument'] = [
                'kind' => $initialDocument->kind->value,
                'nodeId' => $initialDocument->key->nodeId,
                'locale' => $initialDocument->key->locale,
                'version' => $initialDocument->version,
                'baseRevision' => $initialDocument->baseRevision,
                'canonicalHash' => $initialDocument->canonicalHash(),
            ];
        }

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function isEmpty(): bool
    {
        return $this->operations === [];
    }

    /**
     * Builds a DraftPatch from a single command payload (e.g. J3 reset-limit.json).
     *
     * @param  array<string, mixed>  $command
     */
    public static function fromCommand(array $command, string $operationKey, string $locale = 'ru'): self
    {
        $allowed = ['nodeId', 'instance', 'fieldId', 'operation', 'value', 'expectedVersion', 'baseGeneration', 'schemaRef', 'locale', 'variant', 'order', 'slot'];
        foreach (array_keys($command) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new ContentException('unknown_field', 422, "Unknown command field '{$k}'.");
            }
        }

        $nodeId = $command['nodeId'] ?? null;
        $schemaRef = $command['schemaRef'] ?? null;
        $rawVersion = $command['expectedVersion'] ?? null;
        $op = $command['operation'] ?? null;
        $instance = $command['instance'] ?? null;

        if (! is_string($nodeId) || ! is_string($schemaRef) || ! is_string($op)) {
            throw new ContentException('invalid_input', 422, 'Command requires nodeId, schemaRef, and operation.');
        }

        if (is_string($rawVersion) && preg_match('/^d([0-9]+)$/', $rawVersion, $m) === 1) {
            $expectedVersion = (int) $m[1];
        } elseif (is_int($rawVersion)) {
            $expectedVersion = $rawVersion;
        } else {
            throw new ContentException('invalid_expected_version', 422, 'expectedVersion must be int or d<N>.');
        }

        $loc = isset($command['locale']) && is_string($command['locale']) ? $command['locale'] : $locale;

        $operation = match ($op) {
            'reset' => [
                'op' => 'reset_field',
                'instance' => is_string($instance) ? $instance : throw new ContentException('invalid_input', 422, 'instance required.'),
                'fieldId' => is_string($command['fieldId'] ?? null) ? $command['fieldId'] : throw new ContentException('invalid_input', 422, 'fieldId required.'),
            ],
            'set' => [
                'op' => 'set_field',
                'instance' => is_string($instance) ? $instance : throw new ContentException('invalid_input', 422, 'instance required.'),
                'fieldId' => is_string($command['fieldId'] ?? null) ? $command['fieldId'] : throw new ContentException('invalid_input', 422, 'fieldId required.'),
                'value' => array_key_exists('value', $command) ? $command['value'] : throw new ContentException('invalid_input', 422, 'value required.'),
            ],
            'variant' => [
                'op' => 'set_variant',
                'instance' => is_string($instance) ? $instance : throw new ContentException('invalid_input', 422, 'instance required.'),
                'variant' => is_string($command['variant'] ?? null) ? $command['variant'] : throw new ContentException('invalid_input', 422, 'variant required.'),
            ],
            'reorder' => [
                'op' => 'reorder',
                'slot' => is_string($command['slot'] ?? null) ? $command['slot'] : 'main',
                'order' => is_array($command['order'] ?? null) && array_is_list($command['order']) ? $command['order'] : throw new ContentException('invalid_input', 422, 'order list required.'),
            ],
            default => throw new ContentException('unsupported_operation', 422, "Unsupported draft operation '{$op}'."),
        };

        return new self(
            nodeId: $nodeId,
            locale: $loc,
            expectedVersion: $expectedVersion,
            schemaRef: $schemaRef,
            operationKey: $operationKey,
            operations: [$operation],
        );
    }
}

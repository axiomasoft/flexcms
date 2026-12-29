<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

/**
 * Filament studio-mode schema proposal.
 * Carries the base schema.lock digest, stable field ID, permitted operation, and structured payload.
 * Never executes DDL directly from the panel.
 */
final readonly class FormProposal
{
    public const array ALLOWED_OPERATIONS = [
        'add_field',
        'rename_label',
        'expose_field',
        'hide_field',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $baseDigest,
        public string $operation,
        public string $fieldId,
        public array $payload = [],
        public string $channel = 'studio_cli',
        public bool $executeDirectDdl = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'baseDigest' => $this->baseDigest,
            'operation' => $this->operation,
            'fieldId' => $this->fieldId,
            'payload' => $this->payload,
            'channel' => $this->channel,
            'executeDirectDdl' => $this->executeDirectDdl,
        ];
    }
}

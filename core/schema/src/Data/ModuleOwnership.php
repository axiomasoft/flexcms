<?php

declare(strict_types=1);

namespace Flex\Schema\Data;

use Flex\Schema\Enums\ModuleJournal;
use Flex\Schema\Exceptions\SchemaPlanException;

/** One catalog claim. Scope is part of the identity and of the release digest. */
final readonly class ModuleOwnership
{
    public function __construct(
        public ModuleJournal $journal,
        public string $module,
        public string $type,
        public string $reference,
    ) {
        if ($module === '' || $reference === '' || ! in_array($type, ['table', 'column', 'index'], true)) {
            throw new SchemaPlanException('catalog_baseline_corrupt', 'Invalid catalog ownership claim.');
        }
    }

    public static function fromArray(mixed $row): self
    {
        if (! is_array($row) || ! is_string($row['scope'] ?? null)
            || ! is_string($row['module_name'] ?? null) || ! is_string($row['record_type'] ?? null)
            || ! is_string($row['reference'] ?? null)) {
            throw new SchemaPlanException('catalog_baseline_corrupt', 'Expected a scoped catalog ownership claim.');
        }

        return new self(
            ModuleJournal::tryFrom($row['scope']) ?? throw new SchemaPlanException('catalog_baseline_corrupt', 'Unknown ownership journal scope.'),
            $row['module_name'],
            $row['record_type'],
            $row['reference'],
        );
    }

    public function key(): string
    {
        return $this->journal->value.':'.$this->type.':'.$this->reference;
    }

    public static function compare(self $a, self $b): int
    {
        return [$a->journal->value, $a->type, $a->reference, $a->module]
            <=> [$b->journal->value, $b->type, $b->reference, $b->module];
    }

    /** @return array{scope: string, module_name: string, record_type: string, reference: string} */
    public function toArray(): array
    {
        return [
            'scope' => $this->journal->value,
            'module_name' => $this->module,
            'record_type' => $this->type,
            'reference' => $this->reference,
        ];
    }

    /**
     * @param  list<self>  $claims
     * @return list<array{scope: string, module_name: string, record_type: string, reference: string}>
     */
    public static function rows(array $claims): array
    {
        return array_map(static fn (self $claim): array => $claim->toArray(), $claims);
    }
}

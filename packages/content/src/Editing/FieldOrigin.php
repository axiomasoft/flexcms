<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

final readonly class FieldOrigin
{
    /**
     * @param  array<string, array{present: bool, value: mixed, valid: bool}>  $ladder
     * @param  array{present: bool, value?: mixed, source?: string, locked?: bool, error?: string}  $afterReset
     * @param  ?array{present: bool, value?: mixed, source?: string, locked?: bool, error?: string}  $afterResetPreview
     * @param  list<array{source: string, field: string, value: mixed, code: string}>  $shadowedViolations
     */
    public function __construct(
        public string $field,
        public bool $present,
        public mixed $value,
        public ?string $source,
        public bool $locked,
        public bool $hasLocalOverride,
        public array $ladder,
        public array $afterReset,
        public ?array $afterResetPreview = null,
        public array $shadowedViolations = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'present' => $this->present,
            'value' => $this->value,
            'source' => $this->source,
            'locked' => $this->locked,
            'hasLocalOverride' => $this->hasLocalOverride,
            'ladder' => $this->ladder,
            'afterReset' => $this->afterReset,
            'afterResetPreview' => $this->afterResetPreview,
            'shadowedViolations' => $this->shadowedViolations,
        ];
    }
}

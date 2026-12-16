<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class SectionBody
{
    /** @param array<string, mixed> $values */
    public function __construct(
        public array $values,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $values = $data['values'] ?? null;
        if (!is_array($values)) {
            throw new ContentException('invalid_section_body', 422, 'Section document requires values object.');
        }

        return new self($values);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'values' => $this->values === [] ? new \stdClass() : $this->values,
        ];
    }
}

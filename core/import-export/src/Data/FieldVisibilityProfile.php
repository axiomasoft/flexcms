<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Data;

use InvalidArgumentException;

/**
 * Controls which fields are allowed in flat CSV/XLSX import/export rows based on visibility profile.
 */
final readonly class FieldVisibilityProfile
{
    /**
     * @param  list<string>  $allowedVisibilities
     */
    public function __construct(
        public string $name,
        public array $allowedVisibilities,
    ) {
        if (trim($name) === '' || $allowedVisibilities === []) {
            throw new InvalidArgumentException('FieldVisibilityProfile requires a name and at least one allowed visibility.');
        }
    }

    public static function public(): self
    {
        return new self('public', ['public']);
    }

    public static function internal(): self
    {
        return new self('internal', ['public', 'internal']);
    }

    public static function admin(): self
    {
        return new self('admin', ['public', 'internal', 'admin_only']);
    }

    /**
     * Filters a flat row according to a column => visibility map.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $columnVisibilities
     * @return array<string, mixed>
     */
    public function filterRow(array $row, array $columnVisibilities): array
    {
        $filtered = [];
        foreach ($row as $column => $value) {
            $visibility = $columnVisibilities[$column] ?? 'secret';
            if (in_array($visibility, $this->allowedVisibilities, true)) {
                $filtered[$column] = $value;
            }
        }

        return $filtered;
    }
}

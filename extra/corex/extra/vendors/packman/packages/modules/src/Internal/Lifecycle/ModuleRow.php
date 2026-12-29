<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Packman\Attributes\Internal;

/**
 * Typed snapshot of a row read from the `mod_modules` table.
 */
#[Internal]
final readonly class ModuleRow
{
    public function __construct(
        public string $state,
        public string $version,
        public ?string $schemaVersion,
        public string $edition,
    ) {}

    public static function fromRecord(object $row): self
    {
        assert(property_exists($row, 'state') && is_string($row->state));
        assert(property_exists($row, 'version') && is_string($row->version));
        assert(property_exists($row, 'schema_version') && (is_string($row->schema_version) || $row->schema_version === null));
        assert(property_exists($row, 'edition') && is_string($row->edition));

        return new self(
            state: $row->state,
            version: $row->version,
            schemaVersion: $row->schema_version,
            edition: $row->edition,
        );
    }
}

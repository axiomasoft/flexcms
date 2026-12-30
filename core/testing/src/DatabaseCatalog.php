<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

interface DatabaseCatalog
{
    public function host(): string;

    /** @return array{oid: int, comment: ?string}|null */
    public function ownership(string $database): ?array;
}

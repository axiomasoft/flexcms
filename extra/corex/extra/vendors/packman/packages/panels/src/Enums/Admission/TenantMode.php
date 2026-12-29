<?php

declare(strict_types=1);

namespace Packman\Panels\Enums\Admission;

use Packman\Attributes\Api;

/**
 * Whether a panel isolates tenants.
 */
#[Api(since: '1.0')]
enum TenantMode: string
{
    case None = 'none';
    case Required = 'required';

    public function accepts(string $id): bool
    {
        $normalized = strtolower(trim($id));

        return $normalized !== '' && ($this === self::None || ! in_array($normalized, ['global', 'system'], true));
    }
}

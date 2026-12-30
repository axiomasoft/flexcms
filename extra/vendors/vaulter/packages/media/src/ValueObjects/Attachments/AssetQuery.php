<?php

declare(strict_types=1);

namespace Vaulter\Media\ValueObjects\Attachments;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Filter and pagination parameters for browsing reusable CAS assets in the current tenant scope.
 */
#[Api(since: '1.0')]
final readonly class AssetQuery
{
    /**
     * @param list<string> $mimeTypes Exact types (`image/webp`) or wildcards (`image/*`)
     */
    public function __construct(
        public ?string $search = null,
        public array $mimeTypes = [],
        public ?string $collection = null,
        public int $perPage = 24,
        public ?string $cursor = null,
    ) {
        if ($perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('AssetQuery perPage must be between 1 and 100.');
        }
    }
}

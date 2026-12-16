<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Exceptions\PublicationException;

final readonly class FallbackRequest
{
    public function __construct(
        public string $package,
        public int $expectedGeneration,
        public string $operationKey,
        public string $sessionId = 'default',
        public string $fallbackVariant = 'fallback',
    ) {
        if ($package === '' || $expectedGeneration < 1 || $operationKey === '') {
            throw new PublicationException('invalid_fallback_request', 422, 'FallbackRequest requires package, expectedGeneration >= 1, and operationKey.');
        }
    }
}

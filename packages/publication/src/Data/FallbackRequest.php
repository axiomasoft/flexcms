<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Publication\Exceptions\PublicationException;

final readonly class FallbackRequest
{
    public int $expectedReleaseNo;

    public function __construct(
        public string $package,
        public int $expectedGeneration,
        public string $operationKey,
        public string $sessionId = 'default',
        public string $fallbackVariant = 'fallback',
    ) {
        $this->expectedReleaseNo = $expectedGeneration;
        if ($package === '' || $expectedGeneration < 1 || $operationKey === '') {
            throw new PublicationException('invalid_fallback_request', 422, 'FallbackRequest requires package, expectedReleaseNo >= 1, and operationKey.');
        }
    }
}

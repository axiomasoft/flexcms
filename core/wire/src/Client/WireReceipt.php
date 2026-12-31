<?php

declare(strict_types=1);

namespace Flex\Wire\Client;

use Flex\Kernel\Json\JcsDigest;
use Flex\Wire\WireResult;

final readonly class WireReceipt
{
    public bool $replayed;

    public function __construct(
        public string $operationId,
        public JcsDigest $inputHash,
        public WireResult $result,
    ) {
        $this->replayed = $result->replayed;
    }
}

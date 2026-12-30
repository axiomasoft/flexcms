<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Client;

use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Wire\WireResult;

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

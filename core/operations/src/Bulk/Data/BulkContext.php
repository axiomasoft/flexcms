<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Data;

use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class BulkContext
{
    public function __construct(
        public DataScope $scope,
        public string $operationRef,
        public string $kind,
        public string $contractFingerprint,
        public OperationKey $key,
        public string $clientId,
        public JsonDocument $inputRef,
        public JsonDocument $extensionStamp,
    ) {}
}

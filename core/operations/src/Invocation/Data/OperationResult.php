<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Data;

use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OperationResult
{
    public function __construct(public JsonDocument $data, public bool $replayed = false, public JsonDocument $metadata = new JsonDocument('[]'), public ?AcceptedOperation $accepted = null, public ?string $privateWitness = null) {}
}

<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OperationRef
{
    public function __construct(public string $namespace, public string $operationId, public string $resourceRef, public string $incarnation)
    {
        foreach ([$namespace, $operationId, $resourceRef, $incarnation] as $value) {
            if ($value === '' || strlen($value) > 128 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid operation reference.');
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Data;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Bulk\Data\BulkOperationDefinition;
use FlexCMS\Operations\Definition\Data\Operation;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OperationInvocation
{
    /**
     * @param  array<string, string>  $parameters
     */
    public function __construct(public Operation $operation, public RequestContext $context, public JsonDocument $input, public array $parameters, public ?string $idempotencyKey, public ?string $clientId = null, public ?BulkOperationDefinition $bulk = null) {}
}

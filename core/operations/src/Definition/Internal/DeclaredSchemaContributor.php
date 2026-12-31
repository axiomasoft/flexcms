<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Operations\Definition\Contracts\SchemaContributor;
use Flex\Operations\Definition\Data\Operation;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class DeclaredSchemaContributor implements SchemaContributor
{
    #[Override]
    public function response(Operation $operation): array
    {
        return JsonDocuments::map($operation->responseSchema);
    }
}

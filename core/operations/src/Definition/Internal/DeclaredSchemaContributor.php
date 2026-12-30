<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Internal;

use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Operations\Definition\Contracts\SchemaContributor;
use FlexCMS\Operations\Definition\Data\Operation;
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

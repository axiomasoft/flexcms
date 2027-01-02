<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Content\Enums\ContentKind;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/blueprints')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Lists all registered code-first FlexCMS Blueprints with field schemas and optional Draft 2020-12 JSON Schemas.')]
final readonly class InspectBlueprintsOperation
{
    public const string OPERATION_ID = 'cms.blueprint.list';

    public function __construct(
        private BlueprintRegistry $registry,
        private BlueprintTypeGenerator $typeGenerator = new BlueprintTypeGenerator,
    ) {}

    /**
     * @return array{count: int, blueprints: list<array<string, mixed>>}
     */
    public function handle(?ContentKind $kind = null, bool $includeJsonSchema = false): array
    {
        $definitions = $kind instanceof ContentKind
            ? $this->registry->byKind($kind)
            : $this->registry->all();

        $items = [];
        foreach ($definitions as $def) {
            $entry = $def->toArray();
            if ($includeJsonSchema) {
                $entry['jsonSchema'] = $this->typeGenerator->generateJsonSchema($def);
            }
            $items[] = $entry;
        }

        return [
            'count' => count($items),
            'blueprints' => $items,
        ];
    }
}

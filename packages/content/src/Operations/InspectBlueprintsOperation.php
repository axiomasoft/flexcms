<?php

declare(strict_types=1);

namespace FlexCMS\Content\Operations;

use FlexCMS\Content\Blueprints\BlueprintRegistry;
use FlexCMS\Content\Blueprints\BlueprintTypeGenerator;
use FlexCMS\Content\Enums\ContentKind;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.blueprint.list',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Lists all registered code-first FlexCMS Blueprints with field schemas and optional Draft 2020-12 JSON Schemas.',
)]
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
    public function handle(?string $kind = null, bool $includeJsonSchema = false): array
    {
        $parsedKind = $kind !== null && $kind !== '' ? ContentKind::tryFrom(strtolower(trim($kind))) : null;
        $definitions = $parsedKind instanceof ContentKind
            ? $this->registry->byKind($parsedKind)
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

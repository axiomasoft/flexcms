<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Content\Enums\ContentKind;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/blueprints', version: 'v2')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Lists all registered code-first FlexCMS Blueprints with field schemas and optional Draft 2020-12 JSON Schemas.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'kind' => ['type' => 'string', 'description' => 'Filter by ContentKind (single|collection|structure|taxonomy|global)'],
            'includeJsonSchema' => ['type' => 'boolean', 'default' => false],
        ],
        'additionalProperties' => false,
    ],
)]
final readonly class InspectBlueprintsOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.blueprint.list';

    public function __construct(
        private BlueprintRegistry $registry,
        private BlueprintTypeGenerator $typeGenerator = new BlueprintTypeGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{count: int, blueprints: list<array<string, mixed>>}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $kind = is_string($input['kind'] ?? null) ? $input['kind'] : null;
        $rawInclude = $input['includeJsonSchema'] ?? false;
        $includeJsonSchema = is_bool($rawInclude) ? $rawInclude : filter_var($rawInclude, FILTER_VALIDATE_BOOLEAN);

        return $this->execute(kind: $kind, includeJsonSchema: $includeJsonSchema);
    }

    /**
     * @return array{count: int, blueprints: list<array<string, mixed>>}
     */
    public function execute(?string $kind = null, bool $includeJsonSchema = false): array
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

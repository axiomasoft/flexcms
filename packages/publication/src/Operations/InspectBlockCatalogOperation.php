<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Render\Data\BlockRegistry;

#[Operation(
    id: self::OPERATION_ID,
    method: 'GET',
    path: '/cms/blocks',
    ability: 'cms.document.read',
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'slot' => ['type' => 'string', 'description' => 'Optional slot filter (e.g. main)'],
        ],
        'additionalProperties' => false,
    ],
    mcp: true,
    mcpCategory: 'read',
    description: 'Returns all registered declarative blocks with field schemas, allowed slots, and variants.',
)]
final readonly class InspectBlockCatalogOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.block.catalog';

    public function __construct(
        private ?BlockRegistry $registry = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{releaseId: ?string, count: int, blocks: list<array<string, mixed>>}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $slot = is_string($input['slot'] ?? null) ? $input['slot'] : null;

        return $this->execute(slot: $slot);
    }

    /**
     * @return array{releaseId: ?string, count: int, blocks: list<array<string, mixed>>}
     */
    public function execute(?string $slot = null): array
    {
        if (! $this->registry instanceof BlockRegistry) {
            return [
                'releaseId' => null,
                'count' => 0,
                'blocks' => [],
            ];
        }

        $blocks = [];
        foreach ($this->registry->blocks as $key => $spec) {
            $descriptor = $spec->toEditorDescriptor();
            if ($slot !== null && $slot !== '') {
                $allowedSlots = is_array($descriptor['allowedSlots'] ?? null) ? $descriptor['allowedSlots'] : [];
                if (! in_array($slot, $allowedSlots, true)) {
                    continue;
                }
            }
            $blocks[$key] = ['key' => $key] + $descriptor;
        }
        ksort($blocks, SORT_STRING);

        return [
            'releaseId' => $this->registry->releaseId,
            'count' => count($blocks),
            'blocks' => array_values($blocks),
        ];
    }
}

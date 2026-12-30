<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.block.catalog',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Returns all registered declarative blocks with field schemas, allowed slots, and variants.',
)]
final readonly class InspectBlockCatalogOperation
{
    public const string OPERATION_ID = 'cms.block.catalog';

    public function __construct(
        private ?BlockRegistry $registry = null,
    ) {}

    /**
     * @return array{releaseId: ?string, count: int, blocks: list<array<string, mixed>>}
     */
    public function handle(?string $slot = null): array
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

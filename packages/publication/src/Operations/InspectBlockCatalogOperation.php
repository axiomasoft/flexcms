<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Render\Data\BlockRegistry;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/blocks')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Returns all registered declarative blocks with field schemas, allowed slots, and variants.')]
final readonly class InspectBlockCatalogOperation
{
    public const string OPERATION_ID = 'cms.block.catalog';

    public function __construct(
        private ?BlockRegistry $registry = null,
    ) {}

    /**
     * @return array{releaseId: ?string, count: int, blocks: list<array<string, mixed>>}
     */
    public function handle(#[Input('Optional slot filter (e.g. main)')] ?string $slot = null): array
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
            if ($slot !== null) {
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

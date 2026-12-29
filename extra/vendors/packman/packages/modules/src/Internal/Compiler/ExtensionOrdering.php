<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Packman\Attributes\Internal;
use Packman\Foundation\DependencyOrder;
use Packman\Modules\Data\Compiler\NormalizedExtension;
use Packman\Modules\Data\Extenders\Menu;
use Packman\Modules\Exceptions\Compiler\CompilationException;

/**
 * Deterministically orders normalized extension points (priority/id default order
 * and topological menu ordering via DependencyOrder) and aligns compiled menus.
 */
#[Internal]
final readonly class ExtensionOrdering
{
    /**
     * @param  list<NormalizedExtension>  $records
     * @return list<NormalizedExtension>
     */
    public function order(array $records): array
    {
        $grouped = [];

        foreach ($records as $record) {
            $grouped[$record->point][] = $record;
        }

        ksort($grouped);

        $ordered = [];

        foreach ($grouped as $point => $items) {
            array_push($ordered, ...($point === 'menu' ? $this->orderMenus($items) : $this->orderDefault($items)));
        }

        return $ordered;
    }

    /**
     * @param  list<Menu>  $menu
     * @param  list<NormalizedExtension>  $effective
     * @return list<Menu>
     */
    public function orderCompiledMenus(array $menu, array $effective): array
    {
        /** @var array<string, int> $positions */
        $positions = [];
        $index = 0;

        foreach ($effective as $record) {
            if ($record->point === 'menu') {
                $positions[$record->id] = $index++;
            }
        }

        usort($menu, static function (Menu $left, Menu $right) use ($positions): int {
            $leftPos = $positions[$left->panel.':'.$left->handle] ?? 0;
            $rightPos = $positions[$right->panel.':'.$right->handle] ?? 0;

            return $leftPos <=> $rightPos;
        });

        return $menu;
    }

    /**
     * @param  list<NormalizedExtension>  $items
     * @return list<NormalizedExtension>
     */
    private function orderDefault(array $items): array
    {
        usort($items, static function (NormalizedExtension $left, NormalizedExtension $right): int {
            $leftPriority = is_numeric($left->payload['priority'] ?? null) ? (int) $left->payload['priority'] : null;
            $rightPriority = is_numeric($right->payload['priority'] ?? null) ? (int) $right->payload['priority'] : null;

            if ($leftPriority !== null || $rightPriority !== null) {
                $priority = ($rightPriority ?? 0) <=> ($leftPriority ?? 0);

                return $priority !== 0 ? $priority : $left->id <=> $right->id;
            }

            return $left->id <=> $right->id;
        });

        return $items;
    }

    /**
     * @param  list<NormalizedExtension>  $items
     * @return list<NormalizedExtension>
     */
    private function orderMenus(array $items): array
    {
        /** @var array<string, NormalizedExtension> $byId */
        $byId = [];

        foreach ($items as $item) {
            $byId[$item->id] = $item;
        }

        ksort($byId, SORT_STRING);

        /** @var array<string, list<string>> $dependencies */
        $dependencies = [];

        foreach ($byId as $id => $item) {
            if ($item->after === null) {
                $dependencies[$id] = [];

                continue;
            }

            $panel = explode(':', $item->id, 2)[0];
            $dependencies[$id] = [$panel.':'.$item->after];
        }

        $resolution = DependencyOrder::resolve($dependencies);

        if ($resolution->blocked !== []) {
            throw CompilationException::menuCycle(implode(', ', $resolution->blocked));
        }

        return array_map(
            static fn (string $id): NormalizedExtension => $byId[$id],
            $resolution->ordered,
        );
    }
}

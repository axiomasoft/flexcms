<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registries;

use Filament\Navigation\NavigationGroup;
use FlexCMS\Panels\Data\NavGroupContribution;
use FlexCMS\Panels\Data\NavItemContribution;
use FlexCMS\Panels\Data\PanelContribution;
use InvalidArgumentException;

/**
 * Open, declarative navigation registry with deterministic topological ordering (`after:` / `before:`).
 * Never calls `getRouteName()` or `getUrl()` during registration or offline compilation (K09).
 */
final class NavigationRegistry
{
    public const string GROUP_CONTENT = 'content';

    public const string GROUP_STORE = 'store';

    public const string GROUP_COMMUNICATIONS = 'communications';

    public const string GROUP_ACCESS = 'access';

    public const string GROUP_SYSTEM = 'system';

    /** @var array<string, NavGroupContribution> */
    private array $groups = [];

    /** @var array<string, int> */
    private array $groupOrder = [];

    private int $groupSeq = 0;

    /** @var array<string, NavItemContribution> */
    private array $items = [];

    /** @var array<string, int> */
    private array $itemOrder = [];

    private int $itemSeq = 0;

    public static function azGuardNavigationGroup(): string
    {
        return self::GROUP_ACCESS;
    }

    public static function withCoreGroups(): self
    {
        return (new self)
            ->registerGroup(new NavGroupContribution(
                id: self::GROUP_CONTENT,
                labelKey: 'admin.nav.content',
                fallbackLabel: 'Content',
            ))
            ->registerGroup(new NavGroupContribution(
                id: self::GROUP_STORE,
                labelKey: 'admin.nav.store',
                fallbackLabel: 'Store',
                after: self::GROUP_CONTENT,
            ))
            ->registerGroup(new NavGroupContribution(
                id: self::GROUP_COMMUNICATIONS,
                labelKey: 'admin.nav.communications',
                fallbackLabel: 'Communications',
                after: self::GROUP_STORE,
            ))
            ->registerGroup(new NavGroupContribution(
                id: self::GROUP_ACCESS,
                labelKey: 'admin.nav.access',
                fallbackLabel: 'Access',
                after: self::GROUP_COMMUNICATIONS,
            ))
            ->registerGroup(new NavGroupContribution(
                id: self::GROUP_SYSTEM,
                labelKey: 'admin.nav.system',
                fallbackLabel: 'System',
                after: self::GROUP_ACCESS,
            ));
    }

    public function registerGroup(NavGroupContribution $group): self
    {
        if (! isset($this->groupOrder[$group->id])) {
            $this->groupOrder[$group->id] = $this->groupSeq++;
        }
        $this->groups[$group->id] = $group;

        return $this;
    }

    public function registerItem(NavItemContribution $item): self
    {
        if (! isset($this->itemOrder[$item->id])) {
            $this->itemOrder[$item->id] = $this->itemSeq++;
        }
        $this->items[$item->id] = $item;

        return $this;
    }

    public function registerContribution(PanelContribution $contribution): self
    {
        foreach ($contribution->navGroups as $group) {
            $this->registerGroup($group);
        }
        foreach ($contribution->navItems as $item) {
            $this->registerItem($item);
        }

        return $this;
    }

    public function hasGroup(string $id): bool
    {
        return isset($this->groups[$id]);
    }

    public function group(string $id): ?NavGroupContribution
    {
        return $this->groups[$id] ?? null;
    }

    /**
     * Returns registered groups sorted deterministically by `after:`/`before:` constraints,
     * breaking ties by `priority` DESC then registration order.
     *
     * @return list<NavGroupContribution>
     */
    public function groups(): array
    {
        if ($this->groups === []) {
            return [];
        }

        $ids = array_keys($this->groups);
        /** @var array<string, list<string>> $edges */
        $edges = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        foreach ($ids as $id) {
            $edges[$id] = [];
            $inDegree[$id] = 0;
        }

        // Track direct anchors so inserted nodes like `seo (after: content)` precede
        // previously registered successors like `store (after: content)`.
        foreach ($this->groups as $id => $group) {
            if ($group->after !== null && isset($this->groups[$group->after]) && $group->after !== $id) {
                if (! in_array($id, $edges[$group->after], true)) {
                    $edges[$group->after][] = $id;
                    $inDegree[$id]++;
                }
            }
            if ($group->before !== null && isset($this->groups[$group->before]) && $group->before !== $id) {
                if (! in_array($group->before, $edges[$id], true)) {
                    $edges[$id][] = $group->before;
                    $inDegree[$group->before]++;
                }
            }
        }

        $order = $this->topologicalSort(
            ids: $ids,
            edges: $edges,
            inDegree: $inDegree,
            comparator: function (string $a, string $b): int {
                $ga = $this->groups[$a];
                $gb = $this->groups[$b];

                $aUnknownAfter = $ga->after !== null && ! isset($this->groups[$ga->after]);
                $bUnknownAfter = $gb->after !== null && ! isset($this->groups[$gb->after]);
                if ($aUnknownAfter !== $bUnknownAfter) {
                    return $aUnknownAfter ? 1 : -1;
                }

                // When two groups share the same `after:` anchor, prefer explicit later-registered
                // extensions (e.g. `seo` after `content` inserted ahead of `store` after `content`).
                $byPriority = $gb->priority <=> $ga->priority;
                if ($byPriority !== 0) {
                    return $byPriority;
                }

                if ($ga->after !== null && $ga->after === $gb->after) {
                    return $this->groupOrder[$b] <=> $this->groupOrder[$a];
                }

                return $this->groupOrder[$a] <=> $this->groupOrder[$b];
            },
            label: 'navigation group',
        );

        return array_map(fn (string $id): NavGroupContribution => $this->groups[$id], $order);
    }

    /**
     * @param  (callable(string): bool)|null  $featureChecker
     * @param  (callable(string): bool)|null  $permissionChecker
     * @return list<NavItemContribution>
     */
    public function items(
        ?string $groupId = null,
        ?callable $featureChecker = null,
        ?callable $permissionChecker = null,
    ): array {
        /** @var array<string, NavItemContribution> $filtered */
        $filtered = [];
        foreach ($this->items as $id => $item) {
            if ($groupId !== null && $item->groupId !== $groupId) {
                continue;
            }
            if ($item->requiredFeature !== null && $featureChecker !== null && ! $featureChecker($item->requiredFeature)) {
                continue;
            }
            if ($item->requiredPermission !== null && $permissionChecker !== null && ! $permissionChecker($item->requiredPermission)) {
                continue;
            }
            $filtered[$id] = $item;
        }

        if ($filtered === []) {
            return [];
        }

        $ids = array_keys($filtered);
        /** @var array<string, list<string>> $edges */
        $edges = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        foreach ($ids as $id) {
            $edges[$id] = [];
            $inDegree[$id] = 0;
        }

        foreach ($filtered as $id => $item) {
            if ($item->after !== null && isset($filtered[$item->after]) && $item->after !== $id) {
                if (! in_array($id, $edges[$item->after], true)) {
                    $edges[$item->after][] = $id;
                    $inDegree[$id]++;
                }
            }
        }

        $order = $this->topologicalSort(
            ids: $ids,
            edges: $edges,
            inDegree: $inDegree,
            comparator: function (string $a, string $b) use ($filtered): int {
                $bySort = $filtered[$a]->sort <=> $filtered[$b]->sort;
                if ($bySort !== 0) {
                    return $bySort;
                }

                return $this->itemOrder[$a] <=> $this->itemOrder[$b];
            },
            label: 'navigation item',
        );

        return array_map(static fn (string $id): NavItemContribution => $filtered[$id], $order);
    }

    /**
     * Builds Filament 5 NavigationGroup objects keyed by stable non-translated group ID.
     *
     * @return array<string, NavigationGroup>
     */
    public function filamentNavigationGroups(): array
    {
        $result = [];
        foreach ($this->groups() as $group) {
            $navGroup = NavigationGroup::make()
                ->label($group->resolveLabel())
                ->collapsible($group->collapsible);
            if ($group->icon !== null && $group->icon !== '') {
                $navGroup->icon($group->icon);
            }
            $result[$group->id] = $navGroup;
        }

        return $result;
    }

    /**
     * Compiles navigation metadata into a scalar-only array (0 Closures, 0 `getRouteName()` calls).
     *
     * @return array{
     *     groups: list<array{id: string, labelKey: string, fallbackLabel: ?string, after: ?string, before: ?string, icon: ?string, priority: int, collapsible: bool}>,
     *     items: list<array{id: string, groupId: ?string, labelKey: string, target: array{kind: string, target: string, parameters: array<string, bool|float|int|string>}, fallbackLabel: ?string, icon: ?string, requiredPermission: ?string, requiredFeature: ?string, after: ?string, sort: int}>,
     * }
     */
    public function compile(): array
    {
        return [
            'groups' => array_map(
                static fn (NavGroupContribution $group): array => $group->toArray(),
                $this->groups(),
            ),
            'items' => array_map(
                static fn (NavItemContribution $item): array => $item->toArray(),
                $this->items(),
            ),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, list<string>>  $edges
     * @param  array<string, int>  $inDegree
     * @param  callable(string, string): int  $comparator
     * @return list<string>
     */
    private function topologicalSort(
        array $ids,
        array $edges,
        array $inDegree,
        callable $comparator,
        string $label,
    ): array {
        /** @var list<string> $available */
        $available = [];
        foreach ($ids as $id) {
            if ($inDegree[$id] === 0) {
                $available[] = $id;
            }
        }

        /** @var list<string> $result */
        $result = [];
        while ($available !== []) {
            usort($available, $comparator);
            $current = array_shift($available);
            $result[] = $current;

            foreach ($edges[$current] as $next) {
                $inDegree[$next]--;
                if ($inDegree[$next] === 0) {
                    $available[] = $next;
                }
            }
        }

        if (count($result) !== count($ids)) {
            $remaining = array_values(array_diff($ids, $result));
            throw new InvalidArgumentException(sprintf(
                'Cycle detected while sorting %s constraints: %s.',
                $label,
                implode(', ', $remaining),
            ));
        }

        return $result;
    }
}

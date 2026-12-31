<?php

declare(strict_types=1);

namespace Flex\Panels\Registries;

use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Security\PanelPermissions;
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

    /** @var array<string, ?list<string>> */
    private array $groupPanels = [];

    /** @var array<string, int> */
    private array $groupOrder = [];

    private int $groupSeq = 0;

    /** @var array<string, NavItemContribution> */
    private array $items = [];

    /** @var array<string, ?list<string>> */
    private array $itemPanels = [];

    /** @var array<string, ?string> Feature gating the module that owns the item. */
    private array $itemModuleFeatures = [];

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

    /** @param  ?list<string>  $panels */
    public function registerGroup(NavGroupContribution $group, ?array $panels = null): self
    {
        if (! isset($this->groupOrder[$group->id])) {
            $this->groupOrder[$group->id] = $this->groupSeq++;
        }
        $this->groups[$group->id] = $group;
        $this->groupPanels[$group->id] = $this->mergePanelScope(
            $this->groupPanels[$group->id] ?? null,
            array_key_exists($group->id, $this->groupPanels),
            $panels,
        );

        return $this;
    }

    /**
     * @param  ?list<string>  $panels
     * @param  ?string  $moduleFeature  Feature gating the whole owning module, in addition to the item's own.
     */
    public function registerItem(NavItemContribution $item, ?array $panels = null, ?string $moduleFeature = null): self
    {
        if (! isset($this->itemOrder[$item->id])) {
            $this->itemOrder[$item->id] = $this->itemSeq++;
        }
        $this->items[$item->id] = $item;
        $this->itemModuleFeatures[$item->id] = $moduleFeature;
        $this->itemPanels[$item->id] = $this->mergePanelScope(
            $this->itemPanels[$item->id] ?? null,
            array_key_exists($item->id, $this->itemPanels),
            $panels,
        );

        return $this;
    }

    public function registerContribution(PanelContribution $contribution): self
    {
        foreach ($contribution->navGroups as $group) {
            $this->registerGroup($group, $contribution->panels);
        }
        foreach ($contribution->navItems as $item) {
            $this->registerItem($item, $contribution->panels, $contribution->requiredFeature);
        }

        return $this;
    }

    public function hasGroup(string $id, ?string $panelId = null): bool
    {
        if (! isset($this->groups[$id])) {
            return false;
        }

        return $panelId === null || $this->matchesPanel($this->groupPanels[$id] ?? null, $panelId);
    }

    public function group(string $id, ?string $panelId = null): ?NavGroupContribution
    {
        return $this->hasGroup($id, $panelId) ? $this->groups[$id] : null;
    }

    /**
     * Returns registered groups sorted deterministically by `after:`/`before:` constraints,
     * breaking ties by `priority` DESC then registration order.
     *
     * @return list<NavGroupContribution>
     */
    public function groups(?string $panelId = null): array
    {
        /** @var array<string, NavGroupContribution> $scopedGroups */
        $scopedGroups = [];
        foreach ($this->groups as $id => $group) {
            if ($panelId !== null && ! $this->matchesPanel($this->groupPanels[$id] ?? null, $panelId)) {
                continue;
            }
            $scopedGroups[$id] = $group;
        }

        if ($scopedGroups === []) {
            return [];
        }

        $ids = array_keys($scopedGroups);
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
        foreach ($scopedGroups as $id => $group) {
            if ($group->after !== null && isset($scopedGroups[$group->after]) && $group->after !== $id) {
                if (! in_array($id, $edges[$group->after], true)) {
                    $edges[$group->after][] = $id;
                    $inDegree[$id]++;
                }
            }
            if ($group->before !== null && isset($scopedGroups[$group->before]) && $group->before !== $id) {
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
            comparator: function (string $a, string $b) use ($scopedGroups): int {
                $ga = $scopedGroups[$a];
                $gb = $scopedGroups[$b];

                $aUnknownAfter = $ga->after !== null && ! isset($scopedGroups[$ga->after]);
                $bUnknownAfter = $gb->after !== null && ! isset($scopedGroups[$gb->after]);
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

        return array_map(static fn (string $id): NavGroupContribution => $scopedGroups[$id], $order);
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
        ?string $panelId = null,
    ): array {
        /** @var array<string, NavItemContribution> $filtered */
        $filtered = [];
        foreach ($this->items as $id => $item) {
            if ($panelId !== null && ! $this->matchesPanel($this->itemPanels[$id] ?? null, $panelId)) {
                continue;
            }
            if ($groupId !== null && $item->groupId !== $groupId) {
                continue;
            }
            if (! $this->itemFeaturesEnabled($item, $featureChecker)) {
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
    public function filamentNavigationGroups(?string $panelId = null): array
    {
        $result = [];
        foreach ($this->groups($panelId) as $group) {
            $navGroup = NavigationGroup::make()
                ->label($group->resolveLabel(...))
                ->collapsible($group->collapsible);
            if ($group->icon !== null && $group->icon !== '') {
                $navGroup->icon($group->icon);
            }
            $result[$group->id] = $navGroup;
        }

        return $result;
    }

    /**
     * Builds the Filament 5 sidebar entries for declared items.
     *
     * Called once while the panel boots, so labels, URLs, and visibility are closures evaluated per
     * request: routes may not exist yet, and locale, features, and the signed-in user change between
     * requests of one long-lived worker.
     *
     * @return list<NavigationItem>
     */
    public function filamentNavigationItems(string $panelId): array
    {
        $sorts = [];
        $result = [];
        foreach ($this->items(panelId: $panelId) as $item) {
            // Filament orders by sort alone, so an item never sorts ahead of its `after:` anchor.
            $sorts[$item->id] = max($item->sort, $sorts[$item->after ?? ''] ?? $item->sort);

            $result[] = NavigationItem::make($item->id)
                ->label($item->resolveLabel(...))
                ->group($item->groupId)
                ->icon($item->icon)
                ->sort($sorts[$item->id])
                ->url(static fn (): ?string => $item->target->resolveUrl($panelId))
                ->isActiveWhen(static fn (): bool => $item->target->isActive($panelId))
                ->visible(fn (): bool => $this->itemFeaturesEnabled(
                    $item,
                    static fn (string $feature): bool => app(PanelContributionRegistry::class)->hasFeature($feature),
                )
                    && ($item->requiredPermission === null || PanelPermissions::allows($item->requiredPermission))
                    && $item->target->isAccessible());
        }

        return $result;
    }

    /** @param  (callable(string): bool)|null  $featureChecker */
    private function itemFeaturesEnabled(NavItemContribution $item, ?callable $featureChecker): bool
    {
        if ($featureChecker === null) {
            return true;
        }

        return array_all(
            array_filter([$this->itemModuleFeatures[$item->id] ?? null, $item->requiredFeature], is_string(...)),
            static fn (string $feature): bool => $featureChecker($feature),
        );
    }

    /**
     * Compiles navigation metadata into a scalar-only array (0 Closures, 0 `getRouteName()` calls).
     *
     * @return array{
     *     groups: list<array{id: string, labelKey: string, fallbackLabel: ?string, after: ?string, before: ?string, icon: ?string, priority: int, collapsible: bool}>,
     *     items: list<array{id: string, groupId: ?string, labelKey: string, target: array{kind: string, target: string, parameters: array<string, bool|float|int|string>}, fallbackLabel: ?string, icon: ?string, requiredPermission: ?string, requiredFeature: ?string, after: ?string, sort: int}>,
     * }
     */
    public function compile(?string $panelId = null): array
    {
        return [
            'groups' => array_map(
                static fn (NavGroupContribution $group): array => $group->toArray(),
                $this->groups($panelId),
            ),
            'items' => array_map(
                static fn (NavItemContribution $item): array => $item->toArray(),
                $this->items(panelId: $panelId),
            ),
        ];
    }

    /**
     * @param  ?list<string>  $existing
     * @param  ?list<string>  $incoming
     * @return ?list<string>
     */
    private function mergePanelScope(?array $existing, bool $hasExisting, ?array $incoming): ?array
    {
        if (! $hasExisting) {
            return $incoming;
        }

        if ($existing === null || $incoming === null) {
            return null;
        }

        return array_values(array_unique([...$existing, ...$incoming]));
    }

    /**
     * @param  ?list<string>  $panels
     */
    private function matchesPanel(?array $panels, string $panelId): bool
    {
        return $panels === null || in_array($panelId, $panels, true);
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

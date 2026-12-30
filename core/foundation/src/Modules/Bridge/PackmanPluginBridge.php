<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Bridge;

use FlexCMS\Foundation\Modules\Data\CompiledModules;
use Packman\Plugins\Contracts\Registry\PluginInspector;

/**
 * Read-only bridge adapting Packman\Plugins contributions (used by azguard, vaulter,
 * chatom, commerz, e.g. OutboxConsumer slots) into the unified CoreX module registry
 * without modifying extra/vendors/*.
 */
final class PackmanPluginBridge
{
    /** @var array<string, list<array{module: string, id: string, implementation: string, priority: int, key: string|null, source: string}>> */
    private array $slotContributions = [];

    /** @var list<string> */
    private array $pluginIds = [];

    public function __construct(
        private readonly ?PluginInspector $inspector = null,
    ) {}

    public function syncContributions(CompiledModules $compiled): void
    {
        $merged = [];
        $pluginIds = [];

        if ($this->inspector instanceof PluginInspector) {
            foreach ($this->inspector->describe() as $plugin) {
                $pluginIds[] = $plugin->id;
            }
            foreach ($this->inspector->slotContributions() as $slot => $contributions) {
                foreach ($contributions as $contribution) {
                    $merged[$slot][] = [
                        'module' => $contribution->pluginId,
                        'id' => $contribution->id,
                        'implementation' => $contribution->implementation,
                        'priority' => $contribution->priority,
                        'key' => $contribution->key,
                        'source' => 'packman-plugin',
                    ];
                }
            }
        }

        foreach ($compiled->slotTable as $slot => $contributions) {
            foreach ($contributions as $contribution) {
                $merged[$slot][] = [
                    'module' => $contribution['module'],
                    'id' => $contribution['id'],
                    'implementation' => $contribution['implementation'],
                    'priority' => $contribution['priority'],
                    'key' => $contribution['key'],
                    'source' => 'module',
                ];
            }
        }

        foreach ($merged as $slot => $entries) {
            usort($entries, static function (array $a, array $b): int {
                $byPriority = $a['priority'] <=> $b['priority'];

                return $byPriority !== 0 ? $byPriority : strcmp($a['id'], $b['id']);
            });
            $merged[$slot] = $entries;
        }

        ksort($merged, SORT_STRING);
        sort($pluginIds, SORT_STRING);

        $this->slotContributions = $merged;
        $this->pluginIds = array_values(array_unique($pluginIds));
    }

    /**
     * @return list<array{module: string, id: string, implementation: string, priority: int, key: string|null, source: string}>
     */
    public function contributionsForSlot(string $slot): array
    {
        return $this->slotContributions[$slot] ?? [];
    }

    public function hasSlotContribution(string $slot, string $id): bool
    {
        foreach ($this->contributionsForSlot($slot) as $entry) {
            if ($entry['id'] === $id) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function vendorPluginIds(): array
    {
        return $this->pluginIds;
    }
}

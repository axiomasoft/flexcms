<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin;

use Closure;
use Filament\Contracts\Plugin;
use InvalidArgumentException;

/**
 * Bitrix-style extensible registry allowing installed modules to attach
 * Filament 5 plugins to a panel without modifying host provider files.
 */
final class AdminPanelPluginRegistry
{
    /** @var array<string, list<array{id: ?string, entry: Plugin|Closure(): Plugin}>> */
    private array $entries = [];

    /**
     * Registers a Filament plugin instance or lazy factory for the given panel ID.
     *
     * @param  Plugin|(Closure(): Plugin)  $plugin
     */
    public function register(string $panelId, Plugin|Closure $plugin, ?string $id = null): self
    {
        if ($panelId === '' || trim($panelId) !== $panelId) {
            throw new InvalidArgumentException('Panel ID must be a non-empty trimmed string.');
        }

        $pluginId = $plugin instanceof Plugin ? $plugin->getId() : $id;

        if ($pluginId !== null) {
            foreach ($this->entries[$panelId] ?? [] as $existing) {
                if ($existing['id'] === $pluginId) {
                    return $this;
                }
            }
        }

        $this->entries[$panelId][] = [
            'id' => $pluginId,
            'entry' => $plugin,
        ];

        return $this;
    }

    /**
     * Resolves and deduplicates all registered plugins for a panel in registration order.
     *
     * @return list<Plugin>
     */
    public function forPanel(string $panelId): array
    {
        $resolved = [];
        $seen = [];

        foreach ($this->entries[$panelId] ?? [] as $item) {
            $plugin = $item['entry'] instanceof Closure ? ($item['entry'])() : $item['entry'];
            if (! $plugin instanceof Plugin) {
                throw new InvalidArgumentException('Admin panel plugin factory must return an instance of '.Plugin::class.'.');
            }

            $id = $plugin->getId();
            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $resolved[] = $plugin;
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    public function pluginIds(string $panelId): array
    {
        return array_map(static fn (Plugin $plugin): string => $plugin->getId(), $this->forPanel($panelId));
    }

    public function has(string $panelId, string $pluginId): bool
    {
        return in_array($pluginId, $this->pluginIds($panelId), true);
    }
}

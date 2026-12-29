<?php

declare(strict_types=1);

namespace Packman\Filament\Internal\Surface;

use Filament\Panel as FilamentPanel;
use Override;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentPanelPlugin;

/**
 * Runtime composition of multiple compatible enforced {@see FilamentPanelPlugin} instances on a single panel.
 *
 * Uses union for governed abilities and intersection for exclusions so no enforced plugin can weaken another's guardrails.
 */
#[Internal]
final readonly class CompositeFilamentPanelPlugin implements FilamentPanelPlugin
{
    /**
     * @param  array{resources: list<string>, pages: list<string>, widgets: list<string>}  $exclude
     * @param  list<string>  $abilities
     */
    private function __construct(
        private string $id,
        private ?string $guardPanel,
        private array $exclude,
        private array $abilities,
    ) {}

    /**
     * @param  non-empty-list<FilamentPanelPlugin>  $plugins
     */
    public static function from(array $plugins, ?string $guardPanel): self
    {
        $ids = array_map(static fn (FilamentPanelPlugin $plugin): string => $plugin->getId(), $plugins);
        sort($ids, SORT_STRING);

        $abilities = [];

        foreach ($plugins as $plugin) {
            foreach ($plugin->getAbilities() as $ability) {
                $abilities[] = $ability;
            }
        }

        return new self(
            id: 'packman:composite:'.implode('+', $ids),
            guardPanel: $guardPanel,
            exclude: [
                'resources' => self::intersectExclude($plugins, 'resources'),
                'pages' => self::intersectExclude($plugins, 'pages'),
                'widgets' => self::intersectExclude($plugins, 'widgets'),
            ],
            abilities: array_values(array_unique($abilities)),
        );
    }

    #[Override]
    public function getId(): string
    {
        return $this->id;
    }

    #[Override]
    public function register(FilamentPanel $panel): void {}

    #[Override]
    public function boot(FilamentPanel $panel): void {}

    #[Override]
    public function getGuardPanel(): ?string
    {
        return $this->guardPanel;
    }

    #[Override]
    public function isEnforced(): bool
    {
        return true;
    }

    /**
     * @return array{resources: list<string>, pages: list<string>, widgets: list<string>}
     */
    #[Override]
    public function getExclude(): array
    {
        return $this->exclude;
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function getAbilities(): array
    {
        return $this->abilities;
    }

    /**
     * @param  non-empty-list<FilamentPanelPlugin>  $plugins
     * @param  'resources'|'pages'|'widgets'  $surface
     * @return list<string>
     */
    private static function intersectExclude(array $plugins, string $surface): array
    {
        $common = array_values(array_unique($plugins[0]->getExclude()[$surface]));

        for ($i = 1, $count = count($plugins); $i < $count && $common !== []; $i++) {
            $common = array_values(array_intersect($common, $plugins[$i]->getExclude()[$surface]));
        }

        return $common;
    }
}

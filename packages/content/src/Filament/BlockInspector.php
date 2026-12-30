<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class BlockInspector extends Component
{
    public const string ALIAS = 'flexcms-block-inspector';

    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $locale = 'ru';

    /** @var array<string, mixed> */
    public array $codeDefaults = [];

    /** @var array<string, mixed> */
    public array $themeValues = [];

    /** @var array<string, mixed> */
    public array $sectionValues = [];

    /** @var array<string, mixed> */
    public array $localOverrides = [];

    /** @var list<array{op: string, fieldId: string}> */
    public array $pendingOperations = [];

    public function formSchema(): Schema
    {
        return Schema::make()->lazyLoaded();
    }

    /**
     * Resets a local field override using explicit operation = 'reset' (never null).
     *
     * @return array{op: 'reset', fieldId: string}
     */
    public function resetOverride(string $fieldId): array
    {
        unset($this->localOverrides[$fieldId]);

        $operation = [
            'op' => 'reset',
            'fieldId' => $fieldId,
        ];
        $this->pendingOperations[] = $operation;

        return $operation;
    }

    /**
     * Returns the 4-step inheritance ladder for a field: Code -> Theme -> Section -> Local.
     *
     * @return array{
     *     fieldId: string,
     *     layers: array{code: mixed, theme: mixed, section: mixed, local: mixed},
     *     hasLocalOverride: bool,
     *     effective: mixed,
     *     source: 'code'|'theme'|'section'|'local'
     * }
     */
    public function layerLadder(string $fieldId): array
    {
        $hasCode = array_key_exists($fieldId, $this->codeDefaults);
        $hasTheme = array_key_exists($fieldId, $this->themeValues);
        $hasSection = array_key_exists($fieldId, $this->sectionValues);
        $hasLocal = array_key_exists($fieldId, $this->localOverrides);

        $effective = $hasLocal
            ? $this->localOverrides[$fieldId]
            : ($hasSection
                ? $this->sectionValues[$fieldId]
                : ($hasTheme
                    ? $this->themeValues[$fieldId]
                    : ($hasCode ? $this->codeDefaults[$fieldId] : null)));

        $source = $hasLocal ? 'local' : ($hasSection ? 'section' : ($hasTheme ? 'theme' : 'code'));

        return [
            'fieldId' => $fieldId,
            'layers' => [
                'code' => $hasCode ? $this->codeDefaults[$fieldId] : null,
                'theme' => $hasTheme ? $this->themeValues[$fieldId] : null,
                'section' => $hasSection ? $this->sectionValues[$fieldId] : null,
                'local' => $hasLocal ? $this->localOverrides[$fieldId] : null,
            ],
            'hasLocalOverride' => $hasLocal,
            'effective' => $effective,
            'source' => $source,
        ];
    }

    public function render(): View
    {
        /** @var view-string $viewName */
        $viewName = 'content::filament.block-inspector';

        return view($viewName, [
            'fields' => array_values(array_unique([
                ...array_keys($this->codeDefaults),
                ...array_keys($this->themeValues),
                ...array_keys($this->sectionValues),
                ...array_keys($this->localOverrides),
            ])),
        ]);
    }
}

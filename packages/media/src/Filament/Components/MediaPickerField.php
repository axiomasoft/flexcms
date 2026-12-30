<?php

declare(strict_types=1);

namespace FlexCMS\Media\Filament\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Enums\AssetVisibility;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Validation\ValidationException;

final class MediaPickerField extends Field
{
    protected string $view = 'flexcms-media::filament.media-picker-field';

    protected string $targetSlotVisibility = 'public';

    protected ?string $activeSiteId = null;

    /** @var (Closure(string): (array{siteId: string, visibility: string, authorized: bool}|null))|null */
    protected ?Closure $assetResolver = null;

    /** @var (Closure(): bool)|null */
    protected ?Closure $authorizationCallback = null;

    public static function make(?string $name = null): static
    {
        $field = parent::make($name ?? 'media_file_id');
        $field->configureSecurityDehydration();
        $field->hintAction(
            Action::make('pick_media')
                ->label('Select media')
                ->icon(Heroicon::OutlinedPhoto)
                ->slideOver(),
        );

        return $field;
    }

    public function targetVisibility(string|AssetVisibility $visibility): static
    {
        $this->targetSlotVisibility = $visibility instanceof AssetVisibility ? $visibility->value : $visibility;

        return $this;
    }

    public function forSite(string $siteId): static
    {
        $this->activeSiteId = $siteId;

        return $this;
    }

    /**
     * @param  Closure(string): (array{siteId: string, visibility: string, authorized: bool}|null)  $resolver
     */
    public function resolveAssetUsing(Closure $resolver): static
    {
        $this->assetResolver = $resolver;

        return $this;
    }

    /**
     * @param  Closure(): bool  $callback
     */
    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizationCallback = $callback;

        return $this;
    }

    public function getPickerAction(): Action
    {
        return Action::make('pick_media')
            ->label('Select media')
            ->icon(Heroicon::OutlinedPhoto)
            ->slideOver();
    }

    /**
     * Validates a submitted `file_id` directly (used by `dehydrateStateUsing()` and security tests).
     * Fail-closed: rejects unverified identifiers when neither an explicit resolver nor AssetManager is available.
     *
     * @throws ValidationException
     */
    public function validateAndDehydrate(mixed $state): ?string
    {
        $stateKey = isset($this->container) ? ($this->getStatePath() ?? $this->getName()) : $this->getName();

        if ($state === null || $state === '') {
            return null;
        }
        if (! is_string($state)) {
            throw ValidationException::withMessages([
                $stateKey => 'Invalid media asset identifier.',
            ]);
        }

        if ($this->authorizationCallback instanceof Closure && ! ($this->authorizationCallback)()) {
            throw ValidationException::withMessages([
                $stateKey => 'You are not authorized to attach media assets.',
            ]);
        }

        $asset = $this->resolveAsset($state);
        if ($asset === null) {
            throw ValidationException::withMessages([
                $stateKey => 'Selected media asset was not found or cannot be verified.',
            ]);
        }

        if (! $asset['authorized']) {
            throw ValidationException::withMessages([
                $stateKey => 'Access denied for the selected media asset.',
            ]);
        }

        if ($this->activeSiteId !== null && $asset['siteId'] !== $this->activeSiteId) {
            throw ValidationException::withMessages([
                $stateKey => 'Cross-site media asset selection is forbidden.',
            ]);
        }

        if ($this->targetSlotVisibility === AssetVisibility::Public->value && $asset['visibility'] !== AssetVisibility::Public->value) {
            throw ValidationException::withMessages([
                $stateKey => 'Non-public media assets cannot be attached to a public slot.',
            ]);
        }

        return $state;
    }

    /**
     * @return array{siteId: string, visibility: string, authorized: bool}|null
     */
    private function resolveAsset(string $fileId): ?array
    {
        if ($this->assetResolver instanceof Closure) {
            return ($this->assetResolver)($fileId);
        }

        if (function_exists('app') && app()->bound(AssetManager::class) && app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
            $record = app(AssetManager::class)->find($ctx, $fileId);
            if (! $record instanceof AssetRecord || $record->isRevoked()) {
                return null;
            }

            return [
                'siteId' => $record->scopeId,
                'visibility' => $record->visibility->value,
                'authorized' => true,
            ];
        }

        return null;
    }

    protected function configureSecurityDehydration(): void
    {
        $this->dehydrateStateUsing(fn (mixed $state): ?string => $this->validateAndDehydrate($state));
    }
}

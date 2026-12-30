<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Dam\AssetUrlBuilder;
use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Data\TransformSpec;
use FlexCMS\Dam\Enums\AssetVisibility;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use Illuminate\Validation\ValidationException;

/**
 * Scope-aware media picker over `core/dam` (ADR-007, K10).
 * Generates `/media/p/` URLs via `AssetUrlBuilder` and enforces fail-closed IDOR scope
 * checks in `dehydrateStateUsing()` for both `AssetManager` and custom `resolveAssetUsing()`.
 */
class MediaPickerField extends Field
{
    protected string $view = 'flex-admin-kit::filament.media-picker-field';

    protected string $targetSlotVisibility = 'public';

    protected ?string $activeSiteId = null;

    protected ?ScopeDimension $scopeDimension = null;

    /** @var (Closure(string): (array{siteId?: string, scopeId?: string, scopeType?: string, tenantId?: string, visibility: string, authorized: bool}|null))|null */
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

    public function forScope(ScopeDimension $scope): static
    {
        $this->scopeDimension = $scope;
        $this->activeSiteId = $scope->scopeId;

        return $this;
    }

    public function forSite(string $siteId): static
    {
        $this->activeSiteId = $siteId;

        return $this;
    }

    /**
     * @param  Closure(string): (array{siteId?: string, scopeId?: string, scopeType?: string, tenantId?: string, visibility: string, authorized: bool}|null)  $resolver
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

    public function previewUrl(AssetRecord $asset, ?TransformSpec $spec = null, ?string $scopeHandle = null): ?string
    {
        $builder = function_exists('app') && app()->bound(AssetUrlBuilder::class)
            ? app(AssetUrlBuilder::class)
            : new AssetUrlBuilder;

        return $builder->publicUrlForAsset($asset, $spec, $scopeHandle);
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

        $assetScopeId = $asset['scopeId'] ?? $asset['siteId'] ?? null;
        $assetScopeType = $asset['scopeType'] ?? null;
        $assetTenantId = $asset['tenantId'] ?? null;

        $expectedScope = $this->effectiveScope();
        if ($expectedScope instanceof ScopeDimension) {
            if ($assetScopeId === null || $assetScopeId !== $expectedScope->scopeId) {
                throw ValidationException::withMessages([
                    $stateKey => 'Cross-scope media asset selection is forbidden.',
                ]);
            }
            if ($assetScopeType !== null && $assetScopeType !== $expectedScope->scopeType) {
                throw ValidationException::withMessages([
                    $stateKey => 'Cross-scope media asset type mismatch is forbidden.',
                ]);
            }
            if ($assetTenantId !== null && $assetTenantId !== $expectedScope->tenantId) {
                throw ValidationException::withMessages([
                    $stateKey => 'Cross-tenant media asset selection is forbidden.',
                ]);
            }
        } elseif ($this->activeSiteId !== null && ($assetScopeId === null || $assetScopeId !== $this->activeSiteId)) {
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

    private function effectiveScope(): ?ScopeDimension
    {
        if ($this->scopeDimension instanceof ScopeDimension) {
            return $this->scopeDimension;
        }
        if ($this->activeSiteId !== null) {
            return null;
        }
        if (function_exists('app') && app()->bound(ExecutionContext::class)) {
            return app(ExecutionContext::class)->scope;
        }

        return null;
    }

    /**
     * @return array{siteId?: string, scopeId?: string, scopeType?: string, tenantId?: string, visibility: string, authorized: bool}|null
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
                'scopeId' => $record->scopeId,
                'scopeType' => $record->scopeType,
                'tenantId' => $ctx->tenantId,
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

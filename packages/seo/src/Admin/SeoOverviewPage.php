<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Admin;

use FlexCMS\AdminKit\Components\JsonSchemaSettingsForm;
use FlexCMS\AdminKit\Foundation\FlexPage;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Panels\Registries\SettingsSchemaRegistry;
use FlexCMS\Seo\Settings\SeoSettingsDto;
use Illuminate\Database\DatabaseManager;

/**
 * SEO overview & settings page rendered over `JsonSchemaSettingsForm` (`SeoSettingsDto`).
 * Navigation is registered declaratively via `SeoPanelContribution` (`shouldRegisterNavigation(): false`).
 */
final class SeoOverviewPage extends FlexPage
{
    protected static ?string $slug = 'seo/overview';

    protected static ?string $azguardKey = 'seo.settings.manage';

    protected string $view = 'seo::overview';

    /** @var array<string, mixed> */
    public array $settingsState = [];

    /** @var array<string, mixed> */
    public array $settingsBaseline = [];

    /** @var array<string, int> */
    public array $settingsVersions = [];

    /** @var array<string, bool> */
    public array $hasSecrets = [];

    /** @var array<string, bool> */
    public array $envLocked = [];

    public function getTitle(): string
    {
        return 'SEO';
    }

    public function mount(): void
    {
        $this->hydrateSettings();
    }

    public function hydrateSettings(): void
    {
        if (! app()->bound(CascadeSettingsStore::class) || ! app()->bound(DatabaseManager::class)) {
            return;
        }

        $ctx = app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;
        $registry = app()->bound(SettingsSchemaRegistry::class) ? app(SettingsSchemaRegistry::class) : null;
        $hydrated = JsonSchemaSettingsForm::hydrateForScope(
            store: app(CascadeSettingsStore::class),
            connection: app(DatabaseManager::class)->connection(),
            namespace: SeoSettingsDto::NAMESPACE,
            schema: SeoSettingsDto::schema(),
            scopeType: $ctx instanceof ExecutionContext ? 'site' : 'global',
            tenantId: $ctx instanceof ExecutionContext ? $ctx->tenantId : null,
            scopeId: $ctx instanceof ExecutionContext ? $ctx->scope->scopeId : null,
            registry: $registry,
        );

        $this->settingsState = $hydrated['state'];
        $this->settingsBaseline = $hydrated['state'];
        $this->settingsVersions = $hydrated['versions'];
        $this->hasSecrets = $hydrated['hasSecrets'];
        $this->envLocked = $hydrated['envLocked'];
    }

    /** @return list<string> */
    public function saveSettings(): array
    {
        $ctx = app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;
        $registry = app()->bound(SettingsSchemaRegistry::class) ? app(SettingsSchemaRegistry::class) : null;

        $saved = JsonSchemaSettingsForm::saveOverrides(
            store: app(CascadeSettingsStore::class),
            namespace: SeoSettingsDto::NAMESPACE,
            schema: SeoSettingsDto::schema(),
            scopeType: $ctx instanceof ExecutionContext ? 'site' : 'global',
            tenantId: $ctx instanceof ExecutionContext ? $ctx->tenantId : null,
            scopeId: $ctx instanceof ExecutionContext ? $ctx->scope->scopeId : null,
            submittedState: $this->settingsState,
            baselineState: $this->settingsBaseline,
            expectedVersions: $this->settingsVersions,
            foundationSchemas: $registry?->foundation(),
        );

        $this->hydrateSettings();

        return $saved;
    }

    public function resetSetting(string $settingKey): bool
    {
        $ctx = app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;
        $deleted = JsonSchemaSettingsForm::resetOverride(
            store: app(CascadeSettingsStore::class),
            namespace: SeoSettingsDto::NAMESPACE,
            settingKey: $settingKey,
            scopeType: $ctx instanceof ExecutionContext ? 'site' : 'global',
            tenantId: $ctx instanceof ExecutionContext ? $ctx->tenantId : null,
            scopeId: $ctx instanceof ExecutionContext ? $ctx->scope->scopeId : null,
            expectedVersion: $this->settingsVersions[$settingKey] ?? null,
        );

        $this->hydrateSettings();

        return $deleted;
    }
}

<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

/**
 * Cross-cell declarative settings contributor (SDK contract) compiled into the AOT manifest.
 * Implementations return constant declarative data and perform zero I/O.
 */
interface ModuleSettingsContributor
{
    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array;
}

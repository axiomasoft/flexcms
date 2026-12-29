<?php

declare(strict_types=1);

namespace FlexCMS\Content\Migration;

/**
 * Defines the canonical JSON schema version and validators for FlexCMS
 * portable site bundles (`flexcms-site-bundle/1`).
 */
final class SiteBundleSchema
{
    public const string SCHEMA = 'flexcms-site-bundle/1';

    /** @param array<string, mixed> $bundle */
    public static function validate(array $bundle): void
    {
        if (($bundle['schema'] ?? null) !== self::SCHEMA) {
            throw new \InvalidArgumentException('Unsupported site bundle schema; expected '.self::SCHEMA.'.');
        }
        foreach (['pages', 'menus', 'sections'] as $listKey) {
            if (isset($bundle[$listKey]) && (! is_array($bundle[$listKey]) || ! array_is_list($bundle[$listKey]))) {
                throw new \InvalidArgumentException("Bundle key '{$listKey}' must be a list.");
            }
        }
    }
}

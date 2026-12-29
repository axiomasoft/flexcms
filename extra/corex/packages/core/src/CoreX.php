<?php

declare(strict_types=1);

namespace CoreX;

use Composer\InstalledVersions;
use Packman\Attributes\Api;

/**
 * CoreX kernel metadata and runtime capability entry point.
 */
#[Api(since: '2.0.0')]
final class CoreX
{
    public const string VERSION = '2.0.0';

    public const string KERNEL_PACKAGE = 'corex/core';

    /** @return list<string> */
    public static function installedPackages(): array
    {
        if (! class_exists(InstalledVersions::class)) {
            return [];
        }

        $packages = [];
        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if (str_starts_with($name, 'corex/')) {
                $packages[] = $name;
            }
        }
        sort($packages, SORT_STRING);

        return $packages;
    }

    public static function hasPackage(string $package): bool
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package);
    }
}

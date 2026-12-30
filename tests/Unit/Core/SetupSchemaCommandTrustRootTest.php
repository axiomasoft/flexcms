<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use FlexCMS\Setup\Schema\SetupSchemaCommand;
use PHPUnit\Framework\TestCase;

final class SetupSchemaCommandTrustRootTest extends TestCase
{
    public function test_resolves_installed_core_packages_inside_base_path_and_fails_closed_otherwise(): void
    {
        $root = dirname(__DIR__, 3);

        $setupRoot = SetupSchemaCommand::resolveTrustedPackageRoot('flexcms/setup', $root);
        self::assertSame(realpath($root.'/core/setup'), $setupRoot);

        $identityRoot = SetupSchemaCommand::resolveTrustedPackageRoot('flexcms/identity', $root);
        self::assertSame(realpath($root.'/core/identity'), $identityRoot);

        $extRoot = SetupSchemaCommand::resolveTrustedPackageRoot('flexcms/extensions', $root, ['flexcms/extensions' => 1]);
        self::assertSame(realpath($root.'/core/extensions'), $extRoot);

        // Legacy flexcms/delivery and unknown packages MUST fail-closed (null).
        self::assertNull(SetupSchemaCommand::resolveTrustedPackageRoot('flexcms/delivery', $root));
        self::assertNull(SetupSchemaCommand::resolveTrustedPackageRoot('vendor/does-not-exist', $root));
        self::assertNull(SetupSchemaCommand::resolveTrustedPackageRoot('', $root));

        // Package outside basePath MUST fail-closed (null).
        $otherDir = sys_get_temp_dir().'/flexcms-other-base-'.bin2hex(random_bytes(4));
        mkdir($otherDir, 0700, true);
        try {
            self::assertNull(SetupSchemaCommand::resolveTrustedPackageRoot('flexcms/setup', $otherDir));
        } finally {
            @rmdir($otherDir);
        }
    }
}

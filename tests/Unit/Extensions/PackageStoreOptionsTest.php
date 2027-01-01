<?php

declare(strict_types=1);

namespace Tests\Unit\Extensions;

use Flex\Extensions\PackageStoreOptions;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class PackageStoreOptionsTest extends TestCase
{
    public function test_optional_catalog_and_trust_have_explicit_defaults(): void
    {
        $options = PackageStoreOptions::fromConfig(['storage' => ' /srv/packages ', 'catalog' => '', 'trust' => null], '/srv/trust.json');
        self::assertSame('/srv/packages', $options->storageRoot);
        self::assertNull($options->catalogRoot);
        self::assertSame('/srv/trust.json', $options->trustFile);
    }

    public function test_mistyped_or_malformed_paths_do_not_silently_select_other_storage(): void
    {
        foreach ([['storag' => '/tmp'], ['trust' => []], ['catalog' => true], ['storage' => "/tmp\0"]] as $config) {
            try {
                PackageStoreOptions::fromConfig($config, '/srv/trust.json');
                self::fail('Expected invalid package storage configuration.');
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('flex-extensions.', $e->getMessage());
            }
        }
    }
}

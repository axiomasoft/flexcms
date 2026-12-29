<?php

declare(strict_types=1);

namespace Tests\Unit\Setup;

use FlexCMS\Bootstrapper\BootstrapException;
use FlexCMS\Bootstrapper\SetupTtlGuard;
use PHPUnit\Framework\TestCase;

final class SetupTtlGuardTest extends TestCase
{
    public function test_allows_before_30_minutes_and_deletes_file_after_ttl(): void
    {
        $guard = new SetupTtlGuard;
        self::assertSame(1800, $guard->ttlSeconds());

        $file = tempnam(sys_get_temp_dir(), 'flex-setup-');
        self::assertIsString($file);
        file_put_contents($file, '<?php echo "setup";');

        $created = 1_700_000_000;
        $guard->enforceOrDelete($file, $created, $created + 1799);
        self::assertFileExists($file);

        try {
            $guard->enforceOrDelete($file, $created, $created + 1800);
            self::fail('Expired setup file must throw and be removed.');
        } catch (BootstrapException $e) {
            self::assertSame('setup_ttl_expired', $e->errorCode);
            self::assertFileDoesNotExist($file);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Setup;

use Flex\Setup\Host;
use Flex\Setup\InstallFailure;
use Flex\Setup\SyncRestoreEpoch;
use PHPUnit\Framework\TestCase;

final class SyncRestoreEpochTest extends TestCase
{
    public function test_offline_rotation_is_durable_before_the_application_is_refreshed(): void
    {
        $directory = sys_get_temp_dir().'/restore-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $previous = getenv('FLEXCMS_RESTORE_EPOCH');
        $epoch = str_repeat('a', 64);
        $published = null;
        try {
            $sync = new SyncRestoreEpoch(static function (string $current) use ($directory, &$published): void {
                self::assertSame($current, Host::readRestoreEpoch($directory));
                self::assertSame($current, getenv('FLEXCMS_RESTORE_EPOCH'));
                $published = $current;
            });
            $sync->handle($epoch, $directory);
            self::assertSame($epoch, $published);

            $next = str_repeat('b', 64);
            (new SyncRestoreEpoch)->handle($next, $directory);
            self::assertSame($next, Host::readRestoreEpoch($directory));
            self::assertSame($next, getenv('FLEXCMS_RESTORE_EPOCH'));
        } finally {
            putenv($previous === false ? 'FLEXCMS_RESTORE_EPOCH' : 'FLEXCMS_RESTORE_EPOCH='.$previous);
            @unlink($directory.'/'.Host::RESTORE_EPOCH_FILE);
            @rmdir($directory);
        }
    }

    public function test_missing_explicit_private_directory_cannot_advance_process_state(): void
    {
        $previous = getenv('FLEXCMS_RESTORE_EPOCH');
        $sync = new SyncRestoreEpoch(static function (): never {
            self::fail('The application advanced despite a missing destination.');
        });
        $this->expectException(InstallFailure::class);
        $this->expectExceptionMessage('private_dir');
        try {
            $sync->handle(str_repeat('b', 64), sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));
        } finally {
            self::assertSame($previous, getenv('FLEXCMS_RESTORE_EPOCH'));
        }
    }
}

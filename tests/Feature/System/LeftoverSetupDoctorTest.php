<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Flex\System\Release\Console\DoctorCommand;
use Flex\System\Release\WriteBarrier;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class LeftoverSetupDoctorTest extends TestCase
{
    private string $publicDir = '';

    protected function setUp(): void
    {
        $this->publicDir = sys_get_temp_dir().'/flexcms_doctor_'.bin2hex(random_bytes(5));
        mkdir($this->publicDir, 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->publicDir.'/flex-setup.php');
        @rmdir($this->publicDir);
    }

    public function test_doctor_fails_when_flex_setup_remains_in_public_and_passes_when_removed(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        Container::setInstance($app);
        $app->instance(WriteBarrier::class, new WriteBarrier(failClosedWhenUnconfigured: false));

        $setupFile = $this->publicDir.'/flex-setup.php';
        file_put_contents($setupFile, '<?php echo "leftover";');

        $command = new DoctorCommand;
        $command->setLaravel($app);
        $output = new BufferedOutput;
        $exitWithFile = $command->run(new ArrayInput(['--public-path' => $this->publicDir]), $output);
        self::assertSame(Command::FAILURE, $exitWithFile);
        self::assertStringContainsString('leftover_setup_installer', $output->fetch());

        unlink($setupFile);
        $outputClean = new BufferedOutput;
        $exitClean = $command->run(new ArrayInput(['--public-path' => $this->publicDir]), $outputClean);
        self::assertSame(Command::SUCCESS, $exitClean);
        self::assertStringContainsString('flex:doctor OK', $outputClean->fetch());

        // Also ensure WriteBarrier check does not false-positive when unconfigured.
        self::assertFalse($app->make(WriteBarrier::class)->isWriteBlocked());
    }
}

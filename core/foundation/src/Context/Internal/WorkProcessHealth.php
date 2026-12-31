<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use RuntimeException;

#[Internal]
final class WorkProcessHealth
{
    private static bool $processPoisoned = false;

    public function check(): void
    {
        if (self::$processPoisoned) {
            throw new RuntimeException('The worker could not restore its previous work scope.');
        }
    }

    public function stop(Container $container): void
    {
        self::$processPoisoned = true;

        if ($container->resolved('queue.worker')) {
            $worker = $container->make('queue.worker');
            $worker->shouldQuit = true;
        }
    }

    public static function resetForTests(): void
    {
        self::$processPoisoned = false;
    }
}

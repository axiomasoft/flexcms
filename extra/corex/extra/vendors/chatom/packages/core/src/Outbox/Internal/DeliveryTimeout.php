<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryResult;
use Closure;
use Packman\Attributes\Internal;
use RuntimeException;

/** CLI workers interrupt PHP handlers; transports must also configure their own socket timeouts. */
#[Internal]
final class DeliveryTimeout
{
    public static function isAvailable(): bool
    {
        return array_all(['pcntl_alarm', 'pcntl_async_signals', 'pcntl_signal', 'pcntl_signal_get_handler'], fn (string $function): bool => function_exists($function));
    }

    public static function assertAvailable(): void
    {
        if (! self::isAvailable()) {
            throw new RuntimeException('DELIVERY_WORKER_TIMEOUT_UNAVAILABLE');
        }
    }

    /** @param Closure(): DeliveryResult $work */
    public static function run(int $seconds, Closure $work): DeliveryResult
    {
        self::assertAvailable();
        $previous = pcntl_signal_get_handler(SIGALRM);
        $async = pcntl_async_signals(true);
        $alarm = pcntl_alarm(0);
        $started = hrtime(true);

        try {
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('DELIVERY_HANDLER_TIMEOUT');
            });
            pcntl_alarm($seconds);

            return $work();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($async);

            if ($alarm > 0) {
                pcntl_alarm(max(1, $alarm - (int) ((hrtime(true) - $started) / 1_000_000_000)));
            }
        }
    }
}

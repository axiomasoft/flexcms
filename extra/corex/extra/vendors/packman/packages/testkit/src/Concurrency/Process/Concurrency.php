<?php

declare(strict_types=1);

namespace Packman\Testkit\Concurrency\Process;

use Illuminate\Support\Sleep;
use JsonException;
use Packman\Attributes\Api;
use Packman\Testkit\Data\Concurrency\ConcurrencyOutcome;
use RuntimeException;
use Throwable;

/**
 * Forks parallel OS child processes, releases them simultaneously across a pipe barrier, and collects typed JSON outcomes.
 */
#[Api(since: '1.0')]
final class Concurrency
{
    public const int DEFAULT_TIMEOUT_SECONDS = 30;

    /**
     * @param  list<callable(): mixed>  $tasks
     * @return list<ConcurrencyOutcome>
     */
    public static function run(array $tasks, int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS): array
    {
        if (! extension_loaded('pcntl') || ! function_exists('pcntl_fork')) {
            throw new RuntimeException('ext-pcntl is required for Concurrency::run().');
        }

        if ($tasks === []) {
            return [];
        }

        $timeoutSeconds = max(1, $timeoutSeconds);
        $channels = [];
        $pids = [];

        foreach ($tasks as $index => $task) {
            $resultFile = sys_get_temp_dir().'/packman-concurrency-'.bin2hex(random_bytes(8))."-{$index}.json";
            $readySockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $goSockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

            if ($readySockets === false || $goSockets === false) {
                throw new RuntimeException('Failed to create synchronization socket pair.');
            }

            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException("pcntl_fork failed for worker {$index}.");
            }

            if ($pid === 0) {
                fclose($readySockets[0]);
                fclose($goSockets[1]);

                fwrite($readySockets[1], 'ready');
                fflush($readySockets[1]);
                fclose($readySockets[1]);

                fread($goSockets[0], 2);
                fclose($goSockets[0]);

                try {
                    $value = $task();
                    $encoded = json_encode([
                        'succeeded' => true,
                        'value' => $value,
                        'errorClass' => null,
                        'errorMessage' => null,
                    ], JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    $encoded = json_encode([
                        'succeeded' => false,
                        'value' => null,
                        'errorClass' => $exception::class,
                        'errorMessage' => $exception->getMessage(),
                    ], JSON_THROW_ON_ERROR);
                }

                file_put_contents($resultFile, $encoded);
                exit(0);
            }

            fclose($readySockets[1]);
            fclose($goSockets[0]);

            $channels[$index] = [
                'ready' => $readySockets[0],
                'go' => $goSockets[1],
                'file' => $resultFile,
                'pid' => $pid,
            ];
            $pids[$index] = $pid;
        }

        $deadline = microtime(true) + $timeoutSeconds;

        foreach ($channels as $channel) {
            self::awaitReady($channel['ready'], $deadline);
            fclose($channel['ready']);
        }

        foreach ($channels as $channel) {
            fwrite($channel['go'], 'go');
            fflush($channel['go']);
            fclose($channel['go']);
        }

        $outcomes = [];
        foreach ($channels as $index => $channel) {
            $timedOut = ! self::waitForChild($pids[$index], $deadline);

            $raw = is_file($channel['file']) ? file_get_contents($channel['file']) : false;

            if (is_file($channel['file'])) {
                @unlink($channel['file']);
            }

            if ($timedOut) {
                $outcomes[] = new ConcurrencyOutcome(
                    index: $index,
                    pid: $channel['pid'],
                    succeeded: false,
                    errorClass: RuntimeException::class,
                    errorMessage: sprintf('Child process timed out after %d second(s).', $timeoutSeconds),
                );

                continue;
            }

            if (! is_string($raw) || $raw === '') {
                $outcomes[] = new ConcurrencyOutcome(
                    index: $index,
                    pid: $channel['pid'],
                    succeeded: false,
                    errorClass: RuntimeException::class,
                    errorMessage: 'Child process exited without writing an outcome payload.',
                );

                continue;
            }

            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decoded = null;
            }

            if (! is_array($decoded)) {
                $outcomes[] = new ConcurrencyOutcome(
                    index: $index,
                    pid: $channel['pid'],
                    succeeded: false,
                    errorClass: RuntimeException::class,
                    errorMessage: 'Corrupted child outcome payload.',
                );

                continue;
            }

            $outcomes[] = new ConcurrencyOutcome(
                index: $index,
                pid: $channel['pid'],
                succeeded: (bool) ($decoded['succeeded'] ?? false),
                value: $decoded['value'] ?? null,
                errorClass: is_string($decoded['errorClass'] ?? null) ? $decoded['errorClass'] : null,
                errorMessage: is_string($decoded['errorMessage'] ?? null) ? $decoded['errorMessage'] : null,
            );
        }

        return $outcomes;
    }

    /** @param  resource  $stream */
    private static function awaitReady($stream, float $deadline): void
    {
        $remaining = max(0.0, $deadline - microtime(true));
        $seconds = (int) floor($remaining);
        $microseconds = (int) (($remaining - $seconds) * 1_000_000);
        $read = [$stream];
        $write = null;
        $except = null;

        if (@stream_select($read, $write, $except, $seconds, $microseconds) > 0) {
            fread($stream, 5);
        }
    }

    private static function waitForChild(int $pid, float $deadline): bool
    {
        $status = 0;

        while (true) {
            $result = pcntl_waitpid($pid, $status, WNOHANG);

            if ($result === $pid || $result === -1) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, 9);
                }

                pcntl_waitpid($pid, $status);

                return false;
            }

            Sleep::usleep(10_000);
        }
    }
}

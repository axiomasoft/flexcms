<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Support\Sleep;
use JsonException;
use Packman\Attributes\Internal;
use Symfony\Component\Process\Process;

/**
 * One concurrent actor in its own OS process and physical PostgreSQL session.
 */
#[Internal]
final class ProcessWorker
{
    private ?Process $process = null;

    private ?int $backendPid = null;

    /**
     * @param  array<string, mixed>  $config
     * @param  list<array<string, mixed>>  $steps
     */
    public function __construct(
        public readonly string $actor,
        public readonly string $runId,
        private readonly array $config,
        private readonly array $steps,
        private readonly string $isolation,
        private readonly int $statementTimeoutMs,
        private readonly int $lockTimeoutMs,
        private readonly string $payloadDirectory,
    ) {}

    public function start(): void
    {
        $payloadPath = $this->payloadDirectory.'/actor-'.$this->actor.'.json';
        $payload = [
            'run_id' => $this->runId,
            'actor' => $this->actor,
            'connection' => [
                'host' => $this->config['host'],
                'port' => StoredValue::integer($this->config['port']),
                'database' => $this->config['database'],
                'username' => $this->config['username'],
                'password' => $this->config['password'],
            ],
            'isolation' => $this->isolation,
            'statement_timeout_ms' => $this->statementTimeoutMs,
            'lock_timeout_ms' => $this->lockTimeoutMs,
            'steps' => $this->steps,
        ];
        file_put_contents($payloadPath, json_encode($payload, JSON_THROW_ON_ERROR));

        $cwd = getcwd();
        $this->process = new Process(
            command: [PHP_BINARY, $this->actorScript(), $payloadPath],
            cwd: $cwd === false ? null : $cwd,
            timeout: null,
        );
        $this->process->start();
    }

    public function osPid(): ?int
    {
        return $this->process?->getPid();
    }

    public function backendPid(): ?int
    {
        $this->ingestOutput();

        return $this->backendPid;
    }

    public function isRunning(): bool
    {
        return $this->process instanceof Process && $this->process->isRunning();
    }

    public function wait(float $timeoutSeconds): ActorOutcome
    {
        if (! $this->process instanceof Process) {
            return $this->failedOutcome('worker was never started');
        }

        $process = $this->process;
        $startedPid = $process->getPid();
        $deadline = microtime(true) + $timeoutSeconds;
        while ($process->isRunning() && microtime(true) < $deadline) {
            $this->ingestOutput();
            Sleep::usleep(20_000);
        }

        if ($process->isRunning()) {
            $this->kill();

            return new ActorOutcome(
                actor: $this->actor,
                status: 'timeout',
                backendPid: $this->backendPid,
                osPid: $startedPid,
                sqlstate: null,
                message: 'worker exceeded wait timeout',
            );
        }

        $this->ingestOutput();
        $outcome = $this->parseFinalOutcome();

        return new ActorOutcome(
            actor: $outcome->actor,
            status: $outcome->status,
            backendPid: $outcome->backendPid,
            osPid: $startedPid,
            sqlstate: $outcome->sqlstate,
            message: $outcome->message,
        );
    }

    public function terminate(): void
    {
        $this->process?->stop(0.2, SIGTERM);
    }

    public function kill(): void
    {
        if (! $this->process instanceof Process) {
            return;
        }

        $process = $this->process;
        $process->stop(0.0, SIGKILL);
        $deadline = microtime(true) + 2;
        while ($process->isRunning() && microtime(true) < $deadline) {
            Sleep::usleep(20_000);
        }
    }

    public static function bin(string $file): string
    {
        return dirname(__DIR__, 3).'/bin/'.$file;
    }

    private function actorScript(): string
    {
        return self::bin('actor.php');
    }

    private function ingestOutput(): void
    {
        if (! $this->process instanceof Process) {
            return;
        }

        $chunk = $this->process->getIncrementalOutput().$this->process->getIncrementalErrorOutput();
        $lines = preg_split("/\r\n|\n|\r/", $chunk);
        foreach ($lines === false ? [] : $lines as $line) {
            $line = trim($line);

            if (! str_starts_with($line, 'HARNESS ')) {
                continue;
            }

            try {
                $event = json_decode(substr($line, 8), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (! is_array($event)) {
                continue;
            }

            if (isset($event['backend_pid'])) {
                $this->backendPid = StoredValue::integer($event['backend_pid']);
            }
        }
    }

    private function parseFinalOutcome(): ActorOutcome
    {
        $output = ($this->process?->getOutput() ?? '').($this->process?->getErrorOutput() ?? '');
        $status = 'failed';
        $sqlstate = null;
        $message = 'worker exited without a result event';

        $lines = preg_split("/\r\n|\n|\r/", $output);
        foreach ($lines === false ? [] : $lines as $line) {
            $line = trim($line);

            if (! str_starts_with($line, 'HARNESS ')) {
                continue;
            }

            try {
                $event = json_decode(substr($line, 8), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (! is_array($event) || ($event['event'] ?? '') !== 'result') {
                continue;
            }

            $status = StoredValue::string($event['status'] ?? 'failed');
            $sqlstate = isset($event['sqlstate']) ? StoredValue::string($event['sqlstate']) : null;
            $message = isset($event['message']) ? StoredValue::string($event['message']) : null;

            if (isset($event['backend_pid'])) {
                $this->backendPid = StoredValue::integer($event['backend_pid']);
            }
        }

        if ($this->process instanceof Process && ! $this->process->isSuccessful() && $status === 'failed') {
            $message = trim($this->process->getErrorOutput().' '.$message);
        }

        return new ActorOutcome(
            actor: $this->actor,
            status: $status,
            backendPid: $this->backendPid,
            osPid: $this->process?->getPid(),
            sqlstate: $sqlstate,
            message: $message,
        );
    }

    private function failedOutcome(string $message): ActorOutcome
    {
        return new ActorOutcome(
            actor: $this->actor,
            status: 'failed',
            backendPid: $this->backendPid,
            osPid: $this->osPid(),
            sqlstate: null,
            message: $message,
        );
    }
}

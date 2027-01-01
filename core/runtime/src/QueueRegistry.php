<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Kernel\Json\JcsCanonicalizer;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

final class QueueRegistry
{
    /** @var array<string, callable(array<string, bool|int|string|null>): mixed> */
    private array $handlers = [];

    /** @param list<string> $allowedQueues */
    public function __construct(
        private readonly FileSecrets $secrets,
        private readonly ConnectionHygiene $hygiene,
        private readonly QueueFactory $queues,
        private readonly array $allowedQueues,
        private readonly bool $synchronous,
        private readonly string $defaultQueue,
    ) {}

    /** @param callable(array<string, bool|int|string|null>): mixed $handler */
    public function register(string $type, callable $handler): void
    {
        if (preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $type) !== 1 || isset($this->handlers[$type])) {
            throw new InvalidArgumentException('Invalid or duplicate queue job type.');
        }
        $this->handlers[$type] = $handler;
    }

    /** @param array<array-key, mixed> $payload */
    public function seal(string $type, array $payload): string
    {
        $this->hygiene->assertIdle();
        $this->handler($type);
        $this->validatePayload($payload);
        ['kid' => $kid, 'key' => $key] = $this->secrets->key('queue-hmac.json', 32);
        $message = $this->canonical(['kid' => $kid, 'payload' => (object) $payload, 'type' => $type]);
        $envelope = $this->canonical(['message' => $message, 'mac' => hash_hmac('sha256', $message, $key)]);
        $this->assertSize($envelope);

        return $envelope;
    }

    /** @return array{type: string, payload: array<string, bool|int|string|null>} */
    public function open(string $envelope): array
    {
        $this->hygiene->assertIdle();
        $this->assertSize($envelope);
        if ($this->canonicalJson($envelope) !== $envelope) {
            throw new InvalidArgumentException('Queue envelope is not canonical.');
        }
        $outer = json_decode($envelope, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($outer) || count($outer) !== 2) {
            throw new InvalidArgumentException('Invalid signed queue envelope.');
        }
        $message = $outer['message'] ?? null;
        $mac = $outer['mac'] ?? null;
        if (! is_string($message) || ! is_string($mac)) {
            throw new InvalidArgumentException('Invalid signed queue envelope.');
        }
        $decoded = json_decode($message, false, 8, JSON_THROW_ON_ERROR);
        if (! $decoded instanceof stdClass || count(get_object_vars($decoded)) !== 3) {
            throw new InvalidArgumentException('Invalid signed queue message.');
        }
        $type = $decoded->type ?? null;
        $kid = $decoded->kid ?? null;
        $decodedPayload = $decoded->payload ?? null;
        if (! is_string($type) || ! is_string($kid) || ! $decodedPayload instanceof stdClass) {
            throw new InvalidArgumentException('Invalid signed queue message.');
        }
        ['key' => $key] = $this->secrets->key('queue-hmac.json', 32, $kid);
        if (! hash_equals(hash_hmac('sha256', $message, $key), $mac) || $this->canonicalJson($message) !== $message) {
            throw new InvalidArgumentException('Invalid queue signature or canonical message.');
        }
        $payload = get_object_vars($decodedPayload);
        $this->validatePayload($payload);
        $this->handler($type);

        return ['type' => $type, 'payload' => $payload];
    }

    public function execute(string $envelope): mixed
    {
        ['type' => $type, 'payload' => $payload] = $this->open($envelope);

        return ($this->handler($type))($payload);
    }

    /** @param array<array-key, mixed> $payload */
    public function dispatch(string $type, array $payload, ?string $queue = null): mixed
    {
        $envelope = $this->seal($type, $payload);
        if ($this->synchronous) {
            return (new QueueContextBoundary($this, $this->hygiene))->run($envelope);
        }

        $queue ??= $this->defaultQueue;
        if (! in_array($queue, $this->allowedQueues, true)) {
            throw new InvalidArgumentException('Queue is outside the service manifest.');
        }

        return $this->queues->connection('database')->pushRaw(json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => $type,
            'job' => QueueContextBoundary::JOB,
            'data' => ['envelope' => $envelope],
        ], JSON_THROW_ON_ERROR), $queue);
    }

    /** @return callable(array<string, bool|int|string|null>): mixed */
    private function handler(string $type): callable
    {
        return $this->handlers[$type] ?? throw new RuntimeException('Queue job type is unregistered.');
    }

    /**
     * @param  array<array-key, mixed>  $payload
     *
     * @phpstan-assert array<string, bool|int|string|null> $payload
     */
    private function validatePayload(array $payload): void
    {
        if (count($payload) > 64) {
            throw new InvalidArgumentException('Queue payload exceeds 64 keys.');
        }
        foreach ($payload as $key => $value) {
            if (! is_string($key) || $key === '' || ($value !== null && ! is_bool($value) && ! is_string($value) && ! is_int($value))) {
                throw new InvalidArgumentException('Queue payload must be a named scalar map.');
            }
            if (is_int($value) && ($value < -9007199254740991 || $value > 9007199254740991)) {
                throw new InvalidArgumentException('Queue integer exceeds the interoperable JSON range.');
            }
            if (is_string($value) && preg_match('/(?:^|[;{])(?:O|C|E):[0-9]+:"|\A(?:a|s):[0-9]+:/', $value) === 1) {
                throw new InvalidArgumentException('PHP-serialized values cannot cross the queue boundary.');
            }
        }
    }

    private function assertSize(string $envelope): void
    {
        if (strlen($envelope) > 16384) {
            throw new InvalidArgumentException('Queue envelope exceeds 16 KiB.');
        }
    }

    /** @param array<string, mixed> $data */
    private function canonical(array $data): string
    {
        return $this->canonicalJson(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function canonicalJson(string $json): string
    {
        return (new JcsCanonicalizer)->canonicalize($json, zeroFloat: true);
    }
}

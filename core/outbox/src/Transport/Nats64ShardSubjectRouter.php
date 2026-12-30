<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Transport;

use FlexCMS\Kernel\Events\EventEnvelope;
use InvalidArgumentException;

/**
 * Deterministic 64-shard NATS JetStream subject router enforcing shard range [0, 63]
 * and < 300 subject filters per consumer.
 */
final readonly class Nats64ShardSubjectRouter
{
    public const int SHARD_COUNT = 64;

    public const int MAX_CONSUMER_FILTERS = 299;

    private const string IDENTIFIER_PATTERN = '/\A[A-Za-z][A-Za-z0-9_-]{0,62}\z/';

    private const string SUBJECT_PREFIX_PATTERN = '/\A[a-z][a-z0-9_.-]{0,62}\z/';

    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{1,128}\z/';

    public function __construct(
        private string $streamPrefix = 'EVT',
        private string $subjectPrefix = 'outbox.v1',
        private string $hashAlgorithm = 'crc32',
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->streamPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid NATS stream prefix "%s".', $this->streamPrefix));
        }

        if (preg_match(self::SUBJECT_PREFIX_PATTERN, $this->subjectPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid NATS subject prefix "%s".', $this->subjectPrefix));
        }

        if (! in_array($this->hashAlgorithm, ['crc32', 'xxh3', 'fnv1a32'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported shard hash algorithm "%s".', $this->hashAlgorithm));
        }
    }

    public function shardFor(string $accountId): int
    {
        $normalized = self::normalizeAccountToken($accountId);

        $unsigned = match ($this->hashAlgorithm) {
            'xxh3' => (int) (hexdec(substr(hash('xxh3', $normalized), 0, 8))),
            'fnv1a32' => (int) (hexdec(hash('fnv1a32', $normalized))),
            default => (int) sprintf('%u', crc32($normalized)),
        };

        return $unsigned % self::SHARD_COUNT;
    }

    public function streamName(int $shard): string
    {
        self::assertShard($shard);

        return sprintf('%s_S%02d', $this->streamPrefix, $shard);
    }

    public function subjectForAccount(string $accountId, string $eventType): string
    {
        $shard = $this->shardFor($accountId);
        $accountToken = self::normalizeAccountToken($accountId);
        if (preg_match('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*\z/', $eventType) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid eventType "%s" for NATS subject.', $eventType));
        }

        return sprintf('%s.s%02d.%s.%s', $this->subjectPrefix, $shard, $accountToken, $eventType);
    }

    public function subjectFor(EventEnvelope $envelope): string
    {
        return $this->subjectForAccount($envelope->accountId, $envelope->eventType);
    }

    public function route(EventEnvelope $envelope, int $occurredAtMs): NatsRoutedMessage
    {
        $shard = $this->shardFor($envelope->accountId);

        return new NatsRoutedMessage(
            shard: $shard,
            streamName: $this->streamName($shard),
            subject: $this->subjectFor($envelope),
            msgId: $envelope->eventId,
            accountId: $envelope->accountId,
            occurredAtMs: $occurredAtMs,
            envelope: $envelope,
        );
    }

    public function routeTriggerSignal(string $accountId, int $occurredAtMs): NatsRoutedMessage
    {
        $shard = $this->shardFor($accountId);
        $accountToken = self::normalizeAccountToken($accountId);

        return new NatsRoutedMessage(
            shard: $shard,
            streamName: $this->streamName($shard),
            subject: sprintf('%s.s%02d.%s.dirty', $this->subjectPrefix, $shard, $accountToken),
            msgId: sprintf('%s:%d', $accountToken, $occurredAtMs),
            accountId: $accountId,
            occurredAtMs: $occurredAtMs,
        );
    }

    /**
     * Builds consumer subject filters across a shard subset, strictly enforcing < 300 filters per consumer.
     *
     * @param  list<int>  $shards
     * @param  list<string>  $eventPatterns
     * @return list<string>
     */
    public function consumerFilterSubjects(array $shards, array $eventPatterns = ['>']): array
    {
        if ($shards === [] || $eventPatterns === []) {
            throw new InvalidArgumentException('Shards and event patterns must be non-empty.');
        }

        $filters = [];
        foreach ($shards as $shard) {
            self::assertShard($shard);
            foreach ($eventPatterns as $pattern) {
                if ($pattern === '' || preg_match('/\s/', $pattern) === 1) {
                    throw new InvalidArgumentException(sprintf('Invalid NATS subject pattern "%s".', $pattern));
                }
                $filters[] = sprintf('%s.s%02d.*.%s', $this->subjectPrefix, $shard, $pattern);
            }
        }

        $unique = array_values(array_unique($filters));
        if (count($unique) > self::MAX_CONSUMER_FILTERS) {
            throw new InvalidArgumentException(sprintf(
                'Consumer filter count (%d) exceeds the NATS JetStream safety ceiling of < 300 filters.',
                count($unique),
            ));
        }

        return $unique;
    }

    private static function normalizeAccountToken(string $accountId): string
    {
        $hex = strtolower(str_replace('-', '', trim($accountId)));
        if ($hex === '' || preg_match(self::TOKEN_PATTERN, $hex) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid account identifier "%s" for shard routing.', $accountId));
        }

        return $hex;
    }

    private static function assertShard(int $shard): void
    {
        if ($shard < 0 || $shard >= self::SHARD_COUNT) {
            throw new InvalidArgumentException(sprintf('Shard index %d out of range [0, %d].', $shard, self::SHARD_COUNT - 1));
        }
    }
}

<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Events;

use InvalidArgumentException;

/**
 * Declarative registration of an outbox event consumer contributed by a module manifest.
 */
final readonly class ConsumerRegistration
{
    public const string CONSUMER_NAME_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';

    public const int MIN_BATCH_SIZE = 1;

    public const int MAX_BATCH_SIZE = 500;

    private const string EVENT_TYPE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\.v[1-9][0-9]*$/D';

    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /**
     * @throws InvalidArgumentException when the registration is malformed
     */
    public function __construct(
        public string $consumerName,
        public string $eventType,
        public string $handlerClass,
        public int $maxBatchSize = 50,
        public bool $orderedByAggregate = true,
    ) {
        if (preg_match(self::CONSUMER_NAME_PATTERN, $consumerName) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ConsumerRegistration consumerName "%s" must match <module>.<consumer> in lowercase snake_case.',
                $consumerName,
            ));
        }

        if (preg_match(self::EVENT_TYPE_PATTERN, $eventType) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ConsumerRegistration eventType "%s" must be a dotted lowercase name ending with a version suffix (.v1).',
                $eventType,
            ));
        }

        if (preg_match(self::CLASS_NAME_PATTERN, ltrim($handlerClass, '\\')) !== 1) {
            throw new InvalidArgumentException('ConsumerRegistration handlerClass must be a fully qualified class name.');
        }

        if ($maxBatchSize < self::MIN_BATCH_SIZE || $maxBatchSize > self::MAX_BATCH_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'ConsumerRegistration maxBatchSize must be within %d..%d.',
                self::MIN_BATCH_SIZE,
                self::MAX_BATCH_SIZE,
            ));
        }
    }
}

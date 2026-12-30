<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Declares a scenario class (`*Action` / `*Query`) as a canonical platform operation (SDK contract).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Operation
{
    public const string ID_PATTERN = '/^[a-z][a-z0-9_]{1,31}(\.[a-z][a-z0-9_]{1,47}){1,3}$/D';

    public const string VERSION_PATTERN = '/^v[1-9][0-9]{0,2}$/D';

    public const int MIN_TIMEOUT_MS = 201;

    public const int MAX_TIMEOUT_MS = 120_000;

    /**
     * @throws InvalidArgumentException when the declaration violates the operation contract
     */
    public function __construct(
        public string $id,
        public bool $mutation = false,
        public IdempotencyPolicy $idempotency = IdempotencyPolicy::NONE,
        public HitlPolicy $hitl = HitlPolicy::NONE,
        public bool $transactional = true,
        public int $defaultTimeoutMs = 5000,
        public string $summary = '',
        public string $version = 'v1',
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Operation id "%s" must match <domain>.<segment>[.<segment>[.<segment>]] in lowercase snake_case.',
                $id,
            ));
        }

        if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Operation "%s" version "%s" must look like "v1".',
                $id,
                $version,
            ));
        }

        if ($defaultTimeoutMs < self::MIN_TIMEOUT_MS || $defaultTimeoutMs > self::MAX_TIMEOUT_MS) {
            throw new InvalidArgumentException(sprintf(
                'Operation "%s" defaultTimeoutMs must be within %d..%d.',
                $id,
                self::MIN_TIMEOUT_MS,
                self::MAX_TIMEOUT_MS,
            ));
        }

        if ($mutation && $idempotency === IdempotencyPolicy::NONE) {
            throw new InvalidArgumentException(sprintf(
                'Mutation operation "%s" must declare an explicit idempotency policy (OPTIONAL or REQUIRED_JCS_*).',
                $id,
            ));
        }

        if (! $mutation && $idempotency->requiresKey()) {
            throw new InvalidArgumentException(sprintf(
                'Read operation "%s" may only use idempotency NONE or OPTIONAL.',
                $id,
            ));
        }

        if (! $mutation && $hitl === HitlPolicy::REQUIRED_CONFIRMATION_GATE) {
            throw new InvalidArgumentException(sprintf(
                'Read operation "%s" must not require a confirmation gate.',
                $id,
            ));
        }
    }
}

<?php

declare(strict_types=1);

namespace Flex\Sdk\Entity;

use InvalidArgumentException;

/** Hosts supply the legal basis explicitly. A shared package cannot choose a jurisdiction. */
final readonly class RetentionProfile
{
    private const string LEGAL_BASIS_PATTERN = '/^[a-z0-9][a-z0-9_]{1,63}$/D';

    /**
     * @throws InvalidArgumentException when the legal basis is malformed or the period is negative
     */
    public function __construct(
        public string $defaultLegalBasis,
        public bool $supportsLegalHold = false,
        public int $minRetentionDays = 0,
    ) {
        if (preg_match(self::LEGAL_BASIS_PATTERN, $defaultLegalBasis) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RetentionProfile defaultLegalBasis "%s" must be a lowercase policy identifier.',
                $defaultLegalBasis,
            ));
        }

        if ($minRetentionDays < 0) {
            throw new InvalidArgumentException('RetentionProfile minRetentionDays must be >= 0.');
        }
    }
}

<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

use InvalidArgumentException;

/**
 * Declarative entity retention profile (SDK contract): legal basis, statutory 402-FZ legal hold support
 * and minimal retention period in days.
 */
final readonly class RetentionProfile
{
    private const string LEGAL_BASIS_PATTERN = '/^[a-z0-9][a-z0-9_]{1,63}$/D';

    /**
     * @throws InvalidArgumentException when the legal basis is malformed or the period is negative
     */
    public function __construct(
        public string $defaultLegalBasis = '152fz_art21',
        public bool $supportsLegalHold402Fz = false,
        public int $minRetentionDays = 0,
    ) {
        if (preg_match(self::LEGAL_BASIS_PATTERN, $defaultLegalBasis) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RetentionProfile defaultLegalBasis "%s" must be lowercase snake_case (e.g. 152fz_art21).',
                $defaultLegalBasis,
            ));
        }

        if ($minRetentionDays < 0) {
            throw new InvalidArgumentException('RetentionProfile minRetentionDays must be >= 0.');
        }
    }
}

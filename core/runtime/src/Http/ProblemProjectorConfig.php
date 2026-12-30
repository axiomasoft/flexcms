<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use InvalidArgumentException;

/**
 * Host-injected branding/policy for ProblemProjector (S17: the chassis ships only a neutral default prefix).
 */
final readonly class ProblemProjectorConfig
{
    private const string PREFIX_PATTERN = '/\Aurn:[a-z][a-z0-9-]{0,31}(?::[a-z][a-z0-9_-]{0,31}){0,4}:\z/';

    public string $errorUrnPrefix;

    public function __construct(
        string $errorUrnPrefix = 'urn:chassis:error:',
        public bool $emitLegacyV1Code = true,
        public bool $exposeDebugDetails = false,
    ) {
        $normalized = str_ends_with($errorUrnPrefix, ':') ? $errorUrnPrefix : $errorUrnPrefix.':';
        if (preg_match(self::PREFIX_PATTERN, $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid problem type URN prefix "%s".', $errorUrnPrefix));
        }

        $this->errorUrnPrefix = $normalized;
    }

    /**
     * Production environments never expose debug details, whatever the requested flag says.
     */
    #[\NoDiscard]
    public static function forEnvironment(
        string $environment,
        string $errorUrnPrefix = 'urn:chassis:error:',
        bool $emitLegacyV1Code = true,
        bool $exposeDebugDetails = false,
    ): self {
        $isProduction = in_array(strtolower(trim($environment)), ['production', 'prod'], true);

        return new self($errorUrnPrefix, $emitLegacyV1Code, $exposeDebugDetails && ! $isProduction);
    }
}

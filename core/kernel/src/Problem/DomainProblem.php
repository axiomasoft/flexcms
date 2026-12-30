<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Problem;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DomainProblem extends RuntimeException
{
    public const string ERROR_CODE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,63}\z/';

    /**
     * @param  array<string, scalar|null|list<scalar|null>>  $context  Safe non-PII diagnostic context
     * @param  list<FieldViolation>  $violations
     */
    public function __construct(
        public readonly ProblemCategory $category,
        public readonly string $errorCode,
        string $detail,
        public readonly array $context = [],
        public readonly array $violations = [],
        private readonly ?bool $retryable = null,
        private readonly ?int $httpStatusOverride = null,
        private readonly ?string $legacyCode = null,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        if (preg_match(self::ERROR_CODE_PATTERN, $errorCode) !== 1) {
            throw new InvalidArgumentException(sprintf('DomainProblem errorCode "%s" must match <domain>.<snake_reason>.', $errorCode));
        }
        parent::__construct($detail, $this->httpStatus(), $previous);
    }

    public function httpStatus(): int
    {
        return $this->httpStatusOverride ?? $this->category->defaultHttpStatus();
    }

    public function isRetryable(): bool
    {
        return $this->retryable ?? $this->category->isDefaultRetryable();
    }

    public function legacyV1Code(): ?string
    {
        return $this->legacyCode;
    }

    public function problemType(string $urnPrefix = 'urn:app:error:'): string
    {
        return $urnPrefix.str_replace('.', ':', $this->errorCode);
    }
}

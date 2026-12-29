<?php

declare(strict_types=1);

namespace Tenant\Exceptions;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Exceptions\CodedException;
use Tenant\Errors\Enums\TenantErrorCode;
use Tenant\Internal\Validation\ArraySnapshot;
use Throwable;

#[Api(since: '1.0')]
class TenantFailure extends CodedException
{
    /** @var list<Throwable> */
    private readonly array $failures;

    /** @param list<Throwable> $failures */
    public function __construct(private readonly string $failureReason, array $failures = [])
    {
        $this->failures = self::snapshotFailures($failures);
        parent::__construct($failureReason, 0, $this->failures[0] ?? null);
    }

    public function reason(): string
    {
        return $this->failureReason;
    }

    /** @return list<Throwable> */
    public function causes(): array
    {
        return $this->failures;
    }

    /**
     * @param  array<mixed>  $failures
     * @return list<Throwable>
     */
    private static function snapshotFailures(array $failures): array
    {
        $snapshot = [];
        foreach (ArraySnapshot::copy($failures) as $failure) {
            if (! $failure instanceof Throwable) {
                throw new InvalidArgumentException('TenantFailure causes must implement Throwable');
            }
            $snapshot[] = $failure;
        }

        return $snapshot;
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        $code = TenantErrorCode::fromReason($this->failureReason);

        return new ErrorDescriptor(
            code: $code,
            category: $code->category(),
            retryable: $code->isRetryable(),
        );
    }
}

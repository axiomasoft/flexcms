<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Data;

use DateTimeImmutable;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SignalRequest
{
    /** Immutable JSON value. */
    public function __construct(public TenantContext $context, public string $name, public string $correlationKey, public JsonDocument $payload, public string $requestKey, public DateTimeImmutable $expiresAt) {}
}

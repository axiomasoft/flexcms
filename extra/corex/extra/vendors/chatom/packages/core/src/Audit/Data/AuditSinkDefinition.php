<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use ReflectionClass;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AuditSinkDefinition
{
    /** @param class-string<IdempotentAuditSink> $handler */
    public function __construct(public string $destinationId, public string $handler, public int $schemaVersion)
    {
        if ($destinationId === '' || strlen($destinationId) > 128 || preg_match('/^[a-zA-Z0-9._:-]+$/D', $destinationId) !== 1
            || $schemaVersion !== 1 || ! $this->validHandler($handler)) {
            throw new InvalidArgumentException('IDEMPOTENT_AUDIT_SINK_REQUIRED');
        }
    }

    private function validHandler(string $handler): bool
    {
        return is_a($handler, IdempotentAuditSink::class, true) && new ReflectionClass($handler)->isInstantiable();
    }
}

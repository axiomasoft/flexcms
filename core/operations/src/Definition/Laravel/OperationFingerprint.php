<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Laravel;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Operations\Idempotency\Data\IdempotencyScope;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OperationFingerprint
{
    public static function request(OperationInvocation $invocation): string
    {
        return hash('sha256', implode("\0", [
            'corex-operation-request/1',
            $invocation->operation->contractHash,
            JsonCanonical::encode($invocation->parameters),
            JsonCanonical::encode(JsonDocuments::map($invocation->input)),
            ...($invocation->bulk === null ? [] : [JsonCanonical::encode([
                JsonDocuments::map($invocation->bulk->inputRef), JsonDocuments::map($invocation->bulk->extensionStamp),
                $invocation->bulk->rowLimit, $invocation->bulk->timeLimitSeconds,
            ])]),
        ]));
    }

    public static function scope(OperationInvocation $invocation, DataScope $scope): IdempotencyScope
    {
        return new IdempotencyScope(
            scope: $scope,
            clientId: $invocation->clientId,
            apiMajor: $invocation->operation->version,
            operationId: $invocation->operation->id,
        );
    }
}

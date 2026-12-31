<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Internal;

use Closure;
use DateTimeImmutable;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Operations\Bulk\Contracts\BulkOwner;
use Flex\Operations\Bulk\Data\BulkOperation;
use Flex\Operations\Bulk\Enums\BulkOperationStatus;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Packman\Attributes\Internal;

#[Internal]
final readonly class BulkResultReader
{
    /** @param Closure(): ?BulkOwner $owner */
    public function __construct(private Closure $owner) {}

    /** @return array{status: int, body: array<array-key, mixed>} */
    public function read(DataScope $scope, BulkOperation $operation, DateTimeImmutable $now): array
    {
        if ($operation->expiresAt !== null && $operation->expiresAt <= $now) {
            return ['status' => 410, 'body' => ['code' => OperationsErrorCode::BulkResultExpired->value]];
        }

        if ($operation->status !== BulkOperationStatus::Completed || $operation->ownerResultRef === null) {
            return ['status' => 409, 'body' => ['code' => OperationsErrorCode::BulkNotReady->value]];
        }

        $document = ($this->owner)()?->result($operation->definition->context($scope), $operation->ownerResultRef);

        return $document === null
            ? ['status' => 404, 'body' => ['code' => OperationsErrorCode::NotFound->value]]
            : ['status' => 200, 'body' => JsonDocuments::map($document)];
    }
}

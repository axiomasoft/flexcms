<?php

declare(strict_types=1);

namespace Flex\Access\Data;

use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Foundation\Context\ScopeDimension;
use Packman\Attributes\Api;

/** A record's declared assignment scope, validated by the same grammar as stored grants. */
#[Api(since: '1.0')]
final readonly class RecordContext
{
    public const string TENANT_TYPE = 'tenant';

    public AssignmentScopeRef $assignment;

    public function __construct(string $type, string $id)
    {
        $this->assignment = AssignmentScopeRef::of($type, $id);
    }

    public static function tenant(string $accountId): TenantRef
    {
        return TenantRef::of(self::TENANT_TYPE, $accountId);
    }

    public static function fromDimension(ScopeDimension $scope): self
    {
        return new self($scope->scopeType, $scope->scopeId);
    }
}

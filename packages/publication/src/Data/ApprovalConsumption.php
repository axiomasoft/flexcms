<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Exceptions\PublicationException;

final readonly class ApprovalConsumption
{
    public function __construct(
        public string $batchId,
        public string $payloadHash,
    ) {
        if (trim($batchId) === '') {
            throw new PublicationException('invalid_approval_consumption', 422, 'Approval batchId is required.');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $payloadHash) !== 1) {
            throw new PublicationException('invalid_approval_consumption', 422, 'Approval payloadHash must be a 64-character lowercase hex SHA-256 digest.');
        }
    }

    /** @return array<string, string> */
    public static function context(ExecutionContext $scope): array
    {
        // A request can originate on MCP and be approved in the staff panel.
        return array_diff_key($scope->toScalarProjection(), ['channel' => true]);
    }

    /**
     * @param  array<string, array<string, int>>  $revisions
     * @param  list<string>  $reserved
     */
    public static function changes(ExecutionContext $scope, ?int $base, array $revisions, string $theme, string $release, array $reserved): ChangeSet
    {
        return new ChangeSet($base, $revisions, theme: $theme, release: $release, reservedSubtrees: $reserved, supportedLocales: [$scope->locale]);
    }
}

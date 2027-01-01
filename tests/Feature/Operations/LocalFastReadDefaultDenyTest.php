<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\AccessDecision;
use Flex\Access\GuestPrincipal;
use Flex\Access\Principal;
use Flex\Foundation\Context\Contracts\Principal as PrincipalContract;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LocalFastReadDefaultDenyTest extends TestCase
{
    public function test_local_fast_read_denies_by_default_and_never_bypasses_auth(): void
    {
        $denyAll = new class implements AccessChecker
        {
            public function allowed(PrincipalContract $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(PrincipalContract $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $executor = new LocalOperationExecutor($denyAll);
        $scope = new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100');
        $ctx = OperationContext::localFastRead(GuestPrincipal::instance(), $scope, 'ru', 'web');

        $handlerCalled = false;
        $result = $executor->executeRead(
            context: $ctx,
            entityKey: 'cms.page',
            action: 'read',
            input: ['id' => 'p1'],
            handler: static function () use (&$handlerCalled): array {
                $handlerCalled = true;

                return ['id' => 'p1', 'title' => 'Secret'];
            },
        );

        self::assertFalse($handlerCalled, 'Handler must never execute on default-deny.');
        self::assertSame(AccessDecision::Deny, $result->decision);
        self::assertSame(403, $result->status);
        self::assertNull($result->data);
        self::assertSame('forbidden', $result->error);

        // When policy grants Allow, field visibility pruning still applies.
        $staff = OperationContext::localFastRead(Principal::staff('01950000-0000-7000-8000-000000000001'), $scope, 'ru', 'web');
        $allowed = $executor->executeRead(
            context: $staff,
            entityKey: 'cms.page',
            action: 'read',
            input: ['id' => 'p1'],
            handler: static fn (): array => ['id' => 'p1', 'title' => 'Public', 'internal_note' => 'Hidden'],
            allowedFields: ['id', 'title'],
            policy: static fn (): AccessDecision => AccessDecision::Allow,
        );

        self::assertSame(AccessDecision::Allow, $allowed->decision);
        self::assertSame(200, $allowed->status);
        self::assertSame(['id' => 'p1', 'title' => 'Public'], $allowed->data);

        // Mutations are strictly rejected in LocalFastRead mode.
        $this->expectException(InvalidArgumentException::class);
        $executor->assertMutationAllowed($staff);
    }
}

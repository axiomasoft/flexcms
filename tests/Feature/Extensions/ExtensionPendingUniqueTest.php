<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Enums\RequestStage;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\RequestInstall;

require_once __DIR__.'/ExtensionTestCase.php';

final class ExtensionPendingUniqueTest extends ExtensionTestCase
{
    public function test_pending_unique_index_rejects_second_concurrent_request(): void
    {
        $ctx = $this->makeContext();
        $actor = $this->makePrincipal();
        $bytes = $this->signBlockData();
        $digest = hash('sha256', $bytes);
        $this->seedPurchase($digest);

        $requester = $this->services()->make(RequestInstall::class);
        $firstInput = [
            'action' => 'install',
            'operation' => 'op-pending-1',
            'package' => 'pickup.terms',
            'purchase' => self::ENTITLEMENT_ID,
            'version' => '1.0.0',
            'digest' => $digest,
            'expected' => 0,
            'release' => 'b1',
        ];

        $first = $requester->handle($ctx, $actor, $firstInput, $this->conn());
        self::assertSame('op-pending-1', $first);
        // Exact replay of same operation_key is idempotent.
        $replayed = $requester->handle($ctx, $actor, $firstInput, $this->conn());
        self::assertSame($first, $replayed);
        self::assertSame(1, $this->conn()->table('ext_requests')->count());

        try {
            $requester->handle($ctx, $this->makePrincipal(self::TENANT_ID), $firstInput, $this->conn());
            self::fail('Operation replay must belong to its original requester.');
        } catch (ExtensionException $e) {
            self::assertSame('conflict', $e->errorCode);
        }

        // Second distinct pending request for same (installation_id, package_id) hits ext_requests_pending_uq.
        $secondInput = array_replace($firstInput, ['operation' => 'op-pending-2']);
        try {
            $requester->handle($ctx, $actor, $secondInput, $this->conn());
            self::fail('Expected ext_requests_pending_uq to reject second pending request.');
        } catch (ExtensionException $e) {
            self::assertSame('pending_request_exists', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        self::assertSame(1, $this->conn()->table('ext_requests')->count());

        // Once terminal (rejected), a new request for the same package is allowed.
        $claim = $this->services()->make(ClaimRequest::class)->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
        self::assertInstanceOf(PackageLease::class, $claim);
        try {
            $this->services()->make(ClaimRequest::class)->advance($claim, RequestStage::Enabled, [], $this->conn());
            self::fail('Enabling an unverified claim must never skip preparation.');
        } catch (ExtensionException $e) {
            self::assertSame('stage', $e->errorCode);
        }
        $this->services()->make(ClaimRequest::class)->advance($claim, RequestStage::Rejected, ['error_code' => 'package'], $this->conn());

        self::assertSame('op-pending-2', $requester->handle($ctx, $actor, $secondInput, $this->conn()));
        self::assertSame(2, $this->conn()->table('ext_requests')->count());
    }
}

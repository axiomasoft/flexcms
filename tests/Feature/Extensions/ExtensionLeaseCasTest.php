<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Enums\RequestStage;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\RequestInstall;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ExtensionTestCase.php';

final class ExtensionLeaseCasTest extends ExtensionTestCase
{
    public function test_expired_lease_no_and_stale_restore_epoch_fail_cas_with_zero_rows(): void
    {
        $ctx = $this->makeContext(self::EPOCH_A);
        $actor = $this->makePrincipal();
        $bytes = $this->signBlockData();
        $digest = hash('sha256', $bytes);
        $this->seedPurchase($digest);

        $op = $this->services()->make(RequestInstall::class)->handle($ctx, $actor, [
            'action' => 'install',
            'operation' => 'op-lease-1',
            'package' => 'pickup.terms',
            'purchase' => self::ENTITLEMENT_ID,
            'version' => '1.0.0',
            'digest' => $digest,
            'expected' => 0,
            'release' => 'b1',
        ], $this->conn());
        self::assertSame('op-lease-1', $op);

        $leases = $this->services()->make(ClaimRequest::class);

        // Wrong restore_epoch never claims the pending row.
        self::assertNull($leases->next(self::INSTALL_ID, self::EPOCH_B, $this->conn()));

        // Valid claim acquires lease_no = 1 for 60s.
        $claim1 = $leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
        self::assertInstanceOf(PackageLease::class, $claim1);
        self::assertSame(1, $claim1->number);
        self::assertSame(RequestStage::Claimed, $claim1->stage);

        // Second concurrent worker sees idle while lease is active.
        self::assertNull($leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn()));

        // Heartbeat renew succeeds for active owner.
        $leases->renew($claim1, $this->conn());

        // Expire lease in DB so worker 2 takes over with lease_no = 2.
        $this->conn()->table('ext_requests')
            ->where('operation_key', 'op-lease-1')
            ->update(['lease_until' => DB::raw("clock_timestamp() - interval '61 seconds'")]);

        $claim2 = $leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
        self::assertInstanceOf(PackageLease::class, $claim2);
        self::assertSame(2, $claim2->number);

        // Stale claim1 (old lease_no) updates 0 rows and raises lease_lost.
        try {
            $leases->advance($claim1, RequestStage::Verified, [], $this->conn());
            self::fail('Expected lease_lost for stale lease_no.');
        } catch (ExtensionException $e) {
            self::assertSame('lease_lost', $e->errorCode);
        }

        // Stale restore_epoch updates 0 rows and raises lease_lost.
        $staleRow = $this->conn()->table('ext_requests')->where('operation_key', $op)->first();
        self::assertNotNull($staleRow);
        $staleRow->restore_epoch = self::EPOCH_B;
        $wrongEpochClaim = PackageLease::fromRow($staleRow);
        try {
            $leases->renew($wrongEpochClaim, $this->conn());
            self::fail('Expected lease_lost for stale restore_epoch.');
        } catch (ExtensionException $e) {
            self::assertSame('lease_lost', $e->errorCode);
        }

        // Active claim2 completes cleanly with exactly 1 grant and 0 double-apply.
        $applier = $this->services()->make(ApplyPackage::class);
        $applier->handle(
            claim: $claim2,
            scope: $ctx,
            actor: $actor,
            roots: $this->keyring()->trustRoots(),
            bytesProvider: static fn (): string => $bytes,
            db: $this->conn(),
        );

        $row = $this->conn()->table('ext_requests')->where('operation_key', 'op-lease-1')->first();
        self::assertNotNull($row);
        self::assertSame('enabled', $row->stage);
        self::assertNull($row->lease_owner);
        self::assertSame(1, $this->conn()->table('ext_scope_grants')->count());
        self::assertSame(1, $this->conn()->table('ext_scope_grants')->value('grant_version'));
    }
}

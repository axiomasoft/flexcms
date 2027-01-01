<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\DisablePackage;
use Flex\Extensions\PackageStore;
use Flex\Extensions\PackageStoreOptions;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Extensions\ReadGrant;
use Flex\Extensions\RequestInstall;

require_once __DIR__.'/ExtensionTestCase.php';

final class ExtensionEnableNoAutoPublishTest extends ExtensionTestCase
{
    public function test_enable_and_reenable_never_auto_publish_or_restore_hidden_block(): void
    {
        $this->runMigrationFile(dirname(__DIR__, 3).'/packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php');

        // Seed published release r1 + head r1 (without extension block).
        $hash = str_repeat('1', 64);
        $this->conn()->table('pub_releases')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => self::SITE_ID,
            'release_no' => 1,
            'base_release_no' => null,
            'operation_key' => 'seed-rel-1',
            'input_hash' => $hash,
            'subject_id' => self::ACTOR_ID,
            'impact_hash' => $hash,
            'manifest' => json_encode(['documents' => (object) [], 'routes' => [], 'placements' => []], JSON_THROW_ON_ERROR),
            'manifest_hash' => $hash,
            'event_id' => '01950000-0000-7000-8000-000000000777',
            'created_at' => now(),
        ]);
        $this->conn()->table('pub_release_heads')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => self::SITE_ID,
            'release_no' => 1,
            'updated_at' => now(),
        ]);

        $ctx = $this->makeContext();
        $actor = $this->makePrincipal();
        $bytes = $this->signBlockData();
        $digest = hash('sha256', $bytes);
        $this->seedPurchase($digest);

        $requester = new RequestInstall;
        $leases = new ClaimRequest;
        $applier = new ApplyPackage($leases, new PackageStore(new PackageStoreOptions), new EnsureHandler);
        $reader = new ReadGrant($this->conn());

        // 1. Install/enable grant_version = 1 -> pub_release_heads stays at 1 (no auto-publish).
        $requester->handle($ctx, $actor, [
            'action' => 'install',
            'operation' => 'op-en-1',
            'package' => 'pickup.terms',
            'purchase' => self::ENTITLEMENT_ID,
            'version' => '1.0.0',
            'digest' => $digest,
            'expected' => 0,
            'release' => 'b1',
        ], $this->conn());
        $claim1 = $leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
        self::assertInstanceOf(\stdClass::class, $claim1);
        $applier->handle($claim1, $ctx, $actor, $this->keyring()->trustRoots(), static fn (): string => $bytes, $this->conn());

        self::assertSame(1, $this->conn()->table('pub_release_heads')->value('release_no'));
        $refV1 = ReadGrant::reference('pickup.terms', $digest, 1);
        self::assertTrue($reader->forRender($ctx, $refV1, 1, $this->keyring()->trustRoots(), $this->conn())['allowed']);

        // 2. Disable package -> grant_version = 2, enabled = false -> refV1 denied.
        (new DisablePackage)->handle($ctx, $actor, [
            'action' => 'disable',
            'operation' => 'op-dis-2',
            'package' => 'pickup.terms',
            'purchase' => self::ENTITLEMENT_ID,
            'version' => '1.0.0',
            'digest' => $digest,
            'expected' => 1,
            'release' => 'b1',
        ], $this->conn());
        self::assertFalse($reader->forRender($ctx, $refV1, 1, $this->keyring()->trustRoots(), $this->conn())['allowed']);

        // 3. Re-enable WITHOUT PublishRelease -> grant_version = 3, pub_release_heads stays at 1, old refV1 STILL denied!
        $requester->handle($ctx, $actor, [
            'action' => 'enable',
            'operation' => 'op-en-3',
            'package' => 'pickup.terms',
            'purchase' => self::ENTITLEMENT_ID,
            'version' => '1.0.0',
            'digest' => $digest,
            'expected' => 2,
            'release' => 'b1',
        ], $this->conn());
        $claim3 = $leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
        self::assertInstanceOf(\stdClass::class, $claim3);
        $applier->handle($claim3, $ctx, $actor, $this->keyring()->trustRoots(), static fn (): string => $bytes, $this->conn());

        self::assertSame(1, $this->conn()->table('pub_release_heads')->value('release_no'));
        self::assertFalse($reader->forRender($ctx, $refV1, 1, $this->keyring()->trustRoots(), $this->conn())['allowed']);

        // 4. Only explicit new binding with grant_version = 3 is allowed.
        $refV3 = ReadGrant::reference('pickup.terms', $digest, 3);
        self::assertTrue($reader->forRender($ctx, $refV3, 3, $this->keyring()->trustRoots(), $this->conn())['allowed']);
    }
}

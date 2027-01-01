<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Flex\Extensions\ApplyPackage;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\PackageStore;
use Flex\Extensions\PackageStoreOptions;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Extensions\RequestInstall;
use Illuminate\Foundation\Application;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Internal\Gate\TaggedModuleActivationGate;

require_once __DIR__.'/ExtensionTestCase.php';

final class ExtensionDataNoDdlTest extends ExtensionTestCase
{
    public function test_data_package_with_ddl_or_php_is_rejected_before_activation(): void
    {
        $ctx = $this->makeContext();
        $actor = $this->makePrincipal();
        $requester = new RequestInstall;
        $leases = new ClaimRequest;
        $applier = new ApplyPackage($leases, new PackageStore(new PackageStoreOptions), new EnsureHandler);

        $beforeTables = $this->conn()->select(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name',
            [$this->schemaName],
        );

        foreach ([
            ['op' => 'op-ddl-1', 'overrides' => ['values' => ['caption' => 'CREATE TABLE evil (id int)']]],
            ['op' => 'op-php-1', 'overrides' => ['values' => ['caption' => '<?php echo "evil"; ?>']]],
            ['op' => 'op-script-1', 'overrides' => ['script' => 'echo 1;']],
            ['op' => 'op-perm-1', 'overrides' => ['permissions' => ['system.admin']]],
        ] as $case) {
            $bytes = $this->signBlockData($case['overrides']);
            $digest = hash('sha256', $bytes);
            $this->seedPurchase($digest);

            $requester->handle($ctx, $actor, [
                'action' => 'install',
                'operation' => $case['op'],
                'package' => 'pickup.terms',
                'purchase' => self::ENTITLEMENT_ID,
                'version' => '1.0.0',
                'digest' => $digest,
                'expected' => 0,
                'release' => 'b1',
            ], $this->conn());

            $claim = $leases->next(self::INSTALL_ID, self::EPOCH_A, $this->conn());
            self::assertInstanceOf(\stdClass::class, $claim);

            try {
                $applier->handle(
                    claim: $claim,
                    scope: $ctx,
                    actor: $actor,
                    roots: $this->keyring()->trustRoots(),
                    bytesProvider: static fn (): string => $bytes,
                    db: $this->conn(),
                );
                self::fail("Expected {$case['op']} to be rejected before activation.");
            } catch (ExtensionException $e) {
                self::assertContains($e->errorCode, ['data_package_ddl_forbidden', 'invalid_signature_or_data', 'package']);
            }

            $row = $this->conn()->table('ext_requests')->where('operation_key', $case['op'])->first();
            self::assertNotNull($row);
            self::assertSame('rejected', $row->stage);
        }

        $afterTables = $this->conn()->select(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name',
            [$this->schemaName],
        );
        self::assertEquals($beforeTables, $afterTables);
        self::assertSame(0, $this->conn()->table('ext_packages')->count());
        self::assertSame(0, $this->conn()->table('ext_scope_grants')->count());
    }

    public function test_module_activation_gate_is_fail_closed_when_unconfigured(): void
    {
        $scope = new class implements ContextScopeInterface
        {
            public function id(): string
            {
                return 'acc-1';
            }
        };
        $gate = new TaggedModuleActivationGate(new Application(dirname(__DIR__, 3)));
        $decision = $gate->check($scope, 'flexcms/extensions', 'standard');

        self::assertFalse($decision->allowed);
        self::assertSame('activation_gate_unconfigured', $decision->reason);
        self::assertTrue(interface_exists(ModuleActivationGate::class));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Extensions;

use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\ExtensionsModule;
use Flex\Extensions\Packman\ActivationWorker;
use Flex\Extensions\Packman\DeclarativeBlockModule;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\ScopePrincipal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Modules\Compiler\ModuleCompiler;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(HandlerPolicy::class)]
final class HandlerPolicyTest extends TestCase
{
    public function test_allows_declarative_block_only_in_cms_and_store_for_matching_boxed_tenant(): void
    {
        $account = new AccountRef('acc-1', 'acc-1', 'active', [], []);
        $boxed = new TenantContext($account, boxed: true);
        $policy = $this->policy($boxed, ActivationProfile::Cms);
        self::assertTrue($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);
        self::assertTrue($policy->check($boxed, ExtensionsModule::PACKAGE, 'standard')->allowed);
        self::assertFalse($policy->check($boxed, HandlerPolicy::MODULE, 'pro')->allowed);
        self::assertFalse($policy->check($boxed, 'other/module', 'standard')->allowed);

        $unboxed = new TenantContext($account, boxed: false);
        self::assertFalse($policy->check($unboxed, HandlerPolicy::MODULE, 'standard')->allowed);

        $withWorkspace = new TenantContext($account, workspace: new WorkspaceRef('ws-1', 'ws-1', 'default', '/ws-1', null), boxed: true);
        self::assertFalse($policy->check($withWorkspace, HandlerPolicy::MODULE, 'standard')->allowed);

        $siteContext = new TenantContext($account, workspace: new WorkspaceRef('site-1', 'site-1', 'site', '/site-1', null), boxed: true);
        $policy = $this->policy($siteContext, ActivationProfile::Cms);
        self::assertTrue($policy->check($siteContext, HandlerPolicy::MODULE, 'standard')->allowed);
        $sameValueSite = new TenantContext($account, workspace: new WorkspaceRef('site-1', 'site-1', 'site', '/site-1', null), boxed: true);
        self::assertTrue($policy->check($sameValueSite, HandlerPolicy::MODULE, 'standard')->allowed);
        $otherSite = new TenantContext($account, workspace: new WorkspaceRef('site-2', 'site-2', 'site', '/site-2', null), boxed: true);
        self::assertFalse($policy->check($otherSite, HandlerPolicy::MODULE, 'standard')->allowed);
        $policy = $this->policy($boxed, ActivationProfile::Cms);

        $different = new TenantContext(new AccountRef('acc-2', 'acc-2', 'active', [], []), boxed: true);
        self::assertFalse($policy->check($different, HandlerPolicy::MODULE, 'standard')->allowed);

        $policy = $this->policy($boxed, ActivationProfile::Store);
        self::assertTrue($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);

        $policy = $this->policy($boxed, ActivationProfile::Disabled);
        self::assertFalse($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);
    }

    public function test_activation_gate_signature_accepts_no_user_parameter(): void
    {
        $method = new ReflectionMethod(ModuleActivationGate::class, 'check');
        $params = $method->getParameters();
        self::assertCount(3, $params);
        self::assertSame('ctx', $params[0]->getName());
        self::assertSame('module', $params[1]->getName());
        self::assertSame('edition', $params[2]->getName());
    }

    public function test_rejects_data_package_ddl_or_executable_fields(): void
    {
        HandlerPolicy::assertNoDataPackageDdl(['kind' => 'data', 'permissions' => []]);

        foreach ([
            ['migrations' => ['create_evil_table.php']],
            ['ddl' => 'CREATE TABLE evil (id int)'],
            ['script' => 'php'],
            ['permissions' => ['system.admin']],
            ['kind' => 'code'],
        ] as $invalid) {
            try {
                HandlerPolicy::assertNoDataPackageDdl($invalid);
                self::fail('Expected ExtensionException for '.json_encode($invalid));
            } catch (ExtensionException $e) {
                self::assertSame('data_package_ddl_forbidden', $e->errorCode);
            }
        }
    }

    public function test_extensions_module_compiles_offline_without_closures_or_prefix_collision(): void
    {
        $discoverer = new ModuleDiscoverer;
        $compiled = (new ModuleCompiler)->compile([
            $discoverer->fromDefinition(new ExtensionsModule, DiscoverySource::Official),
            $discoverer->fromDefinition(new DeclarativeBlockModule, DiscoverySource::Official),
        ]);

        self::assertFalse($compiled->containsClosures);
        self::assertSame('flexcms/extensions', $compiled->blockTable['extension.notice']);
        self::assertSame('flexcms/extensions', $compiled->permissionTable['extensions.install']);
        self::assertSame('flexcms/extensions', $compiled->permissionTable['extensions.disable']);
    }

    public function test_only_the_current_worker_can_activate_and_failed_work_clears_its_authority(): void
    {
        $current = new TenantContext(new AccountRef('acc', 'acc', 'active', [], []), boxed: true);
        $worker = new ActivationWorker;
        $policy = $this->policy($current, ActivationProfile::Cms, $worker);
        $principal = new ScopePrincipal('user', 'operator');
        $scope = new DataScope('deployment', 'acc', null, 'binding', 1, 'inc', str_repeat('a', 64), 'user', 'operator');
        $module = new ModuleRef(HandlerPolicy::MODULE);
        self::assertTrue($policy->inspect($principal, $scope, $module));
        self::assertFalse($policy->enable($principal, $scope, $module));
        try {
            $worker->run('operator', static function () use ($policy, $principal, $scope, $module, $worker): void {
                self::assertTrue($policy->enable($principal, $scope, $module));
                $worker->run('another', static function (): void {});
            });
            self::fail('Nested activation must not replace the first worker.');
        } catch (ExtensionException $e) {
            self::assertSame('handler', $e->errorCode);
        }
        self::assertFalse($policy->enable($principal, $scope, $module));
    }

    private function policy(TenantContext $current, ActivationProfile $profile, ?ActivationWorker $worker = null): HandlerPolicy
    {
        $contexts = self::createStub(TenantContextResolver::class);
        $contexts->method('current')->willReturn($current);

        return new HandlerPolicy($contexts, $profile, $worker ?? new ActivationWorker, true);
    }
}

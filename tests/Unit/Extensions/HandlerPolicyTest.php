<?php

declare(strict_types=1);

namespace Tests\Unit\Extensions;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Installation\SitesActivation;
use FlexCMS\Sites\SitesModule;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HandlerPolicy::class)]
final class HandlerPolicyTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    public function test_allows_declarative_block_only_in_cms_and_store_for_matching_boxed_tenant(): void
    {
        $account = new AccountRef('acc-1', 'acc-1', 'active', [], []);
        $boxed = new TenantContext($account, boxed: true);
        $this->bindContext($boxed, 'cms');

        $policy = new HandlerPolicy;
        self::assertTrue($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);
        self::assertFalse($policy->check($boxed, HandlerPolicy::MODULE, 'pro')->allowed);
        self::assertFalse($policy->check($boxed, 'other/module', 'standard')->allowed);

        $unboxed = new TenantContext($account, boxed: false);
        self::assertFalse($policy->check($unboxed, HandlerPolicy::MODULE, 'standard')->allowed);

        $withWorkspace = new TenantContext($account, workspace: new WorkspaceRef('ws-1', 'ws-1', 'default', '/ws-1', null), boxed: true);
        self::assertFalse($policy->check($withWorkspace, HandlerPolicy::MODULE, 'standard')->allowed);

        $different = new TenantContext(new AccountRef('acc-2', 'acc-2', 'active', [], []), boxed: true);
        self::assertFalse($policy->check($different, HandlerPolicy::MODULE, 'standard')->allowed);

        $this->bindContext($boxed, 'store');
        self::assertTrue($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);

        $this->bindContext($boxed, 'studio');
        self::assertFalse($policy->check($boxed, HandlerPolicy::MODULE, 'standard')->allowed);
    }

    public function test_delegates_sites_owner_check_to_sites_activation(): void
    {
        $account = new AccountRef('acc-1', 'acc-1', 'active', [], []);
        $boxed = new TenantContext($account, boxed: true);
        $this->bindContext($boxed, 'cms');
        Container::getInstance()->instance(SitesActivation::class, new SitesActivation);

        $policy = new HandlerPolicy;
        self::assertTrue($policy->check($boxed, SitesModule::owner(), 'standard')->allowed);
        self::assertFalse($policy->check($boxed, SitesModule::owner(), 'enterprise')->allowed);
    }

    private function bindContext(TenantContext $current, string $profile): void
    {
        $container = Container::getInstance();
        $container->instance(TenantContextResolver::class, new readonly class($current) implements TenantContextResolver
        {
            public function __construct(private TenantContext $tenant) {}

            public function current(): TenantContext
            {
                return $this->tenant;
            }
        });
        $container->instance(ProfileRuntimeContext::class, new readonly class($profile) implements ProfileRuntimeContext
        {
            public function __construct(private string $name) {}

            public function profile(): string
            {
                return $this->name;
            }

            /** @return list<string> */
            public function providers(): array
            {
                return [];
            }

            /** @return array<string, class-string> */
            public function modules(): array
            {
                return [];
            }

            /** @return array<string, int> */
            public function schemaModules(): array
            {
                return [];
            }

            /** @return array<string, mixed> */
            public function release(): array
            {
                return [];
            }

            public function lock(): string
            {
                return '';
            }

            public function schemaMap(): string
            {
                return '';
            }

            /** @return array<string, string> */
            public function writers(): array
            {
                return [];
            }

            /** @return array<string, mixed> */
            public function permissions(): array
            {
                return [];
            }

            public function hasCapability(string $capability): bool
            {
                return false;
            }

            public function assertConsistent(): void {}
        });
    }
}

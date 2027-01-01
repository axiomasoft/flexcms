<?php

declare(strict_types=1);

namespace Tests\Unit\Setup;

use Closure;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\ScopeAuthority;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Setup\Host;
use Flex\Setup\InstallerAuthority;
use Flex\Setup\InstallFailure;
use Flex\Setup\VerifiedInstall;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class VerifiedInstallTest extends TestCase
{
    public function test_install_tokens_expire_even_after_a_failure_and_cannot_reenter_the_same_authority(): void
    {
        $app = self::createStub(Application::class);
        $app->method('runningInConsole')->willReturn(true);
        $tenants = self::createStub(TenantContextResolver::class);
        $tenant = new TenantContext(new AccountRef('owner', 'boxed', 'active', [], []));
        $tenants->method('current')->willReturn($tenant);
        $scopes = self::createStub(ScopeAuthority::class);
        $binding = new PhysicalBinding('deployment', 'binding', 1, 'instance', str_repeat('a', 64));
        $scopes->method('resolve')->willReturn($binding);
        $db = self::createStub(DatabaseManager::class);
        $connection = self::createStub(Connection::class);
        $db->method('connection')->willReturn($connection);
        $verifier = $this->createMock(PhysicalBindingVerifier::class);
        $verifier->expects(self::exactly(3))->method('verify')->with($binding, $tenant, $connection);
        $authority = new InstallerAuthority($app, Request::create('/'), $tenants, $scopes, $verifier, $db);

        $prior = getenv('SITES_INSTALLER_ID');
        putenv('SITES_INSTALLER_ID='.Host::id('subject', 'installation'));
        try {
            $expired = null;
            self::denied(static fn () => VerifiedInstall::run($authority, 'other', static fn (): null => null));
            try {
                VerifiedInstall::run($authority, 'installation', static function (VerifiedInstall $install) use ($authority, &$expired): never {
                    $expired = $install;
                    self::denied(static fn () => VerifiedInstall::run($authority, 'installation', static fn (): null => null));
                    throw new InstallFailure('interrupted');
                });
            } catch (InstallFailure $failure) {
                self::assertSame('interrupted', $failure->getMessage());
            }

            self::assertInstanceOf(VerifiedInstall::class, $expired);
            self::denied($expired->account(...));
            VerifiedInstall::run($authority, 'installation', static function (VerifiedInstall $current) use ($expired): void {
                self::denied($expired->account(...));
                self::assertSame('owner', $current->account());
            });
        } finally {
            putenv($prior === false ? 'SITES_INSTALLER_ID' : 'SITES_INSTALLER_ID='.$prior);
        }
    }

    /** @param Closure(): mixed $attempt */
    private static function denied(Closure $attempt): void
    {
        try {
            $attempt();
            self::fail('An invalid installation capability was accepted.');
        } catch (InstallFailure $failure) {
            self::assertSame('installer', $failure->getMessage());
        }
    }
}

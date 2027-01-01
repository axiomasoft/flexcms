<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Foundation\Audit\Contracts\SynchronousAuditWriter;
use Flex\Foundation\Context\Contracts\ImpersonationService;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Authentication\Internal\Http\Controllers\LogoutController;
use Flex\Tenancy\Authentication\Internal\Http\Controllers\OidcLoginController;
use Flex\Tenancy\Authentication\Internal\Oidc\IdTokenVerifier;
use Flex\Tenancy\Authentication\Internal\Oidc\JwksKeySet;
use Flex\Tenancy\Authentication\Internal\Oidc\OidcClient;
use Flex\Tenancy\Authentication\Internal\Oidc\OidcDiscovery;
use Flex\Tenancy\Identity\Contracts\IdentitySyncer;
use Flex\Tenancy\Impersonation\Contracts\ImpersonationAuditSink;
use Flex\Tenancy\Impersonation\Contracts\ImpersonationGrantStore;
use Flex\Tenancy\Impersonation\Internal\DatabaseImpersonationGrantStore;
use Flex\Tenancy\Impersonation\Internal\DatabaseImpersonationService;
use Flex\Tenancy\Impersonation\Internal\DualImpersonationAuditSink;
use Flex\Tenancy\Laravel\Support\ImpersonationPolicy;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AuthenticationRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $options = $app->make(TenancyOptions::class);
        $app->scoped(
            ImpersonationGrantStore::class,
            static fn (Application $app): ImpersonationGrantStore => new DatabaseImpersonationGrantStore(
                connections: $app->make(ConnectionResolverInterface::class),
                centralConnection: $options->centralConnection,
            ),
        );
        $app->scoped(
            ImpersonationAuditSink::class,
            static fn (Application $app): ImpersonationAuditSink => new DualImpersonationAuditSink(
                connections: $app->make(ConnectionResolverInterface::class),
                writer: $app->make(SynchronousAuditWriter::class),
                contexts: $app->make(TenantContextResolver::class),
                id: static fn (): string => (string) Str::uuid7(),
                centralConnection: $options->centralConnection,
            ),
        );
        $app->singleton(
            OidcDiscovery::class,
            static fn (Application $app): OidcDiscovery => new OidcDiscovery(
                http: $app->make(HttpFactory::class),
                cache: $app->make(CacheFactory::class),
                issuer: (string) $options->oidcIssuer,
                cacheStore: $options->oidcDiscoveryCacheStore,
                cacheTtl: $options->oidcDiscoveryCacheTtl,
            ),
        );

        $app->singleton(
            JwksKeySet::class,
            static fn (Application $app): JwksKeySet => new JwksKeySet(
                http: $app->make(HttpFactory::class),
                cache: $app->make(CacheFactory::class),
                cacheStore: $options->oidcJwksCacheStore,
                cacheTtl: $options->oidcJwksCacheTtl,
                refetchCooldownSeconds: $options->oidcJwksRefetchCooldownSeconds,
            ),
        );

        $app->singleton(
            IdTokenVerifier::class,
            static fn (Application $app): IdTokenVerifier => new IdTokenVerifier(
                jwks: $app->make(JwksKeySet::class),
                issuer: (string) $options->oidcIssuer,
                clientId: (string) $options->oidcClientId,
                allowedAlgs: $options->oidcAllowedAlgs,
                leewaySeconds: $options->oidcLeewaySeconds,
            ),
        );

        $app->singleton(
            OidcClient::class,
            static fn (Application $app): OidcClient => new OidcClient(
                http: $app->make(HttpFactory::class),
                discovery: $app->make(OidcDiscovery::class),
                clientId: (string) $options->oidcClientId,
                clientSecret: $options->oidcClientSecret?->reveal(),
                redirectUri: (string) $options->oidcRedirectUri,
            ),
        );

        $app->singleton(
            LogoutController::class,
            static fn (Application $app): LogoutController => new LogoutController(
                auth: $app->make(AuthFactory::class),
                connections: $app->make(ConnectionResolverInterface::class),
                clock: $app->make(ClockInterface::class),
                options: $options,
            ),
        );
        $app->scoped(
            OidcLoginController::class,
            static fn (Application $app): OidcLoginController => new OidcLoginController(
                discovery: $app->make(OidcDiscovery::class),
                client: $app->make(OidcClient::class),
                verifier: $app->make(IdTokenVerifier::class),
                syncer: $app->make(IdentitySyncer::class),
                impersonation: $app->make(ImpersonationService::class),
                impersonationPolicy: $app->make(ImpersonationPolicy::class),
                options: $options,
                auth: $app->make(AuthFactory::class),
                connections: $app->make(ConnectionResolverInterface::class),
                clock: $app->make(ClockInterface::class),
                contexts: $app->make(TenantContextResolver::class),
            ),
        );

        // Rebind the boxed NullImpersonationService
        // to the cloud implementation whenever the OIDC lane itself is
        // active; DatabaseImpersonationService::start() is only ever
        // reached when `oidc.impersonation.enabled` ALSO gates it open
        // (OidcLoginController::impersonationClaim()) — binding it here
        // unconditionally within this block just means the container
        // has something to resolve for OidcLoginController's
        // constructor regardless of that inner sub-flag.
        $app->scoped(
            ImpersonationService::class,
            static fn (Application $app): DatabaseImpersonationService => new DatabaseImpersonationService(
                policy: $app->make(ImpersonationPolicy::class),
                grants: $app->make(ImpersonationGrantStore::class),
                audit: $app->make(ImpersonationAuditSink::class),
                accounts: $app->make(AccountRead::class),
                contexts: $app->make(TenantContextResolver::class),
                session: $app->make('request')->hasSession()
                    ? $app->make('request')->session()
                    : $app->make('session.store'),
                auth: $app->make(AuthFactory::class),
                events: $app->make(Dispatcher::class),
                clock: $app->make(ClockInterface::class),
                guard: $options->oidcGuard,
                centralConnection: $options->centralConnection,
            ),
        );
    }
}

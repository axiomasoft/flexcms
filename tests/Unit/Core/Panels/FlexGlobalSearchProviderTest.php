<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Filament\FilamentManager;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\Panel;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Panels\Contracts\ScopedSearchProvider;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\SearchResultItem;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Pages\SettingsOverviewPage;
use Flex\Panels\Registries\SearchProviderRegistry;
use Flex\Panels\Search\FlexGlobalSearchProvider;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use UnitEnum;

final class FlexGlobalSearchProviderTest extends TestCase
{
    private ?Container $previousContainer = null;

    private ?Application $app = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $app = new Application(dirname(__DIR__, 4));
        $this->app = $app;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $panel = Panel::make()->id('admin')->path('admin')->authGuard('staff');
        $filament = new FilamentManager;
        $filament->setCurrentPanel($panel);
        $app->instance('filament', $filament);

        $app->instance(ExecutionContext::class, new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', 'site-a'),
            locale: 'en',
            channel: 'admin',
            restoreEpoch: str_repeat('a', 64),
            appId: 'app-cms',
        ));
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        $this->app = null;
        parent::tearDown();
    }

    public function test_enforces_required_permission_fail_closed_across_auth_states(): void
    {
        $app = $this->app;
        self::assertInstanceOf(Application::class, $app);

        $protected = new PermissionedSearchProvider('articles', 'Articles', 'articles.view');
        $public = new PermissionedSearchProvider('docs', 'PublicDocs', null);

        $registry = (new SearchProviderRegistry)
            ->register($protected)
            ->register($public);
        $app->instance(SearchProviderRegistry::class, $registry);

        $provider = new FlexGlobalSearchProvider;

        // 1. 'auth' not bound -> fail-closed.
        $unboundResults = $provider->getResults('alpha');
        self::assertInstanceOf(GlobalSearchResults::class, $unboundResults);
        $unboundCategories = $unboundResults->getCategories();
        self::assertFalse($unboundCategories->has('Articles'));
        self::assertTrue($unboundCategories->has('PublicDocs'));
        self::assertSame(0, $protected->searchCalls);

        // 2. 'auth' bound, unauthenticated -> fail-closed.
        $guestFactory = new StubAuthFactory(new StubAuthGuard(null));
        $app->instance('auth', $guestFactory);

        $guestResults = $provider->getResults('alpha');
        self::assertInstanceOf(GlobalSearchResults::class, $guestResults);
        $guestCategories = $guestResults->getCategories();
        self::assertFalse($guestCategories->has('Articles'));
        self::assertTrue($guestCategories->has('PublicDocs'));
        self::assertSame(0, $protected->searchCalls);
        self::assertSame(['staff'], $guestFactory->requestedGuards);

        // 3. Authenticated user does not implement Authorizable -> fail-closed.
        $nonAuthzFactory = new StubAuthFactory(new StubAuthGuard(new NonAuthorizableUser));
        $app->instance('auth', $nonAuthzFactory);

        $nonAuthzResults = $provider->getResults('alpha');
        self::assertInstanceOf(GlobalSearchResults::class, $nonAuthzResults);
        $nonAuthzCategories = $nonAuthzResults->getCategories();
        self::assertFalse($nonAuthzCategories->has('Articles'));
        self::assertTrue($nonAuthzCategories->has('PublicDocs'));
        self::assertSame(0, $protected->searchCalls);

        // 4a. Authorizable user lacking required permission -> denied.
        $deniedFactory = new StubAuthFactory(new StubAuthGuard(new AuthorizableStubUser([])));
        $app->instance('auth', $deniedFactory);

        $deniedResults = $provider->getResults('alpha');
        self::assertInstanceOf(GlobalSearchResults::class, $deniedResults);
        $deniedCategories = $deniedResults->getCategories();
        self::assertFalse($deniedCategories->has('Articles'));
        self::assertTrue($deniedCategories->has('PublicDocs'));
        self::assertSame(0, $protected->searchCalls);

        // 4b. Authorizable user with required permission -> allowed on panel's 'staff' guard.
        $allowedFactory = new StubAuthFactory(new StubAuthGuard(new AuthorizableStubUser(['articles.view'])));
        $app->instance('auth', $allowedFactory);

        $allowedResults = $provider->getResults('alpha');
        self::assertInstanceOf(GlobalSearchResults::class, $allowedResults);
        $allowedCategories = $allowedResults->getCategories();
        self::assertTrue($allowedCategories->has('Articles'));
        self::assertTrue($allowedCategories->has('PublicDocs'));
        self::assertSame(1, $protected->searchCalls);
        self::assertSame(['staff'], $allowedFactory->requestedGuards);
    }

    public function test_escape_like_pattern_and_settings_target_resolution(): void
    {
        self::assertSame('plain', FlexGlobalSearchProvider::escapeLikePattern('plain'));
        self::assertSame('50\\%\\_off\\\\now', FlexGlobalSearchProvider::escapeLikePattern('50%_off\\now'));
        self::assertSame('\\%\\%', FlexGlobalSearchProvider::escapeLikePattern('%%'));

        $defaultSetting = new SettingsContribution(
            key: 'site.title',
            category: 'general',
            label: 'Site Title',
        );
        $defaultTarget = $defaultSetting->resolveTarget();
        self::assertSame(NavTarget::KIND_PAGE, $defaultTarget->kind);
        self::assertSame(SettingsOverviewPage::class, $defaultTarget->target);
        self::assertSame(['search' => 'site.title'], $defaultTarget->parameters);

        $customTarget = NavTarget::url('/custom/settings/path');
        $customSetting = new SettingsContribution(
            key: 'site.custom',
            category: 'general',
            label: 'Custom',
            target: $customTarget,
        );
        self::assertSame($customTarget, $customSetting->resolveTarget());
    }
}

final class PermissionedSearchProvider implements ScopedSearchProvider
{
    public int $searchCalls = 0;

    public function __construct(
        private readonly string $id,
        private readonly string $category,
        private readonly ?string $permission,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function category(): string
    {
        return $this->category;
    }

    public function scopeColumn(): string
    {
        return 'site_id';
    }

    public function scopeId(ExecutionContext $context): string
    {
        return $context->scope->scopeId;
    }

    public function requiredPermission(): ?string
    {
        return $this->permission;
    }

    public function search(string $query, ExecutionContext $context, int $limit = 50): array
    {
        $this->searchCalls++;

        return [
            new SearchResultItem(
                title: $this->category.': '.$query,
                url: '/'.$this->id.'/1',
                category: $this->category,
            ),
        ];
    }
}

final class StubAuthFactory implements AuthFactory
{
    /** @var list<string|null> */
    public array $requestedGuards = [];

    public function __construct(private readonly Guard $guard) {}

    public function guard($name = null): Guard
    {
        $this->requestedGuards[] = $name instanceof UnitEnum ? $name->name : $name;

        return $this->guard;
    }

    public function shouldUse($name): void {}
}

final class StubAuthGuard implements Guard
{
    public function __construct(private ?Authenticatable $user) {}

    public function check(): bool
    {
        return $this->user instanceof Authenticatable;
    }

    public function guest(): bool
    {
        return ! $this->check();
    }

    public function user(): ?Authenticatable
    {
        return $this->user;
    }

    public function id(): ?int
    {
        return $this->user instanceof Authenticatable ? 1 : null;
    }

    /** @param array<mixed> $credentials */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    public function hasUser(): bool
    {
        return $this->user instanceof Authenticatable;
    }

    public function setUser(Authenticatable $user): static
    {
        $this->user = $user;

        return $this;
    }
}

final class NonAuthorizableUser implements Authenticatable
{
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return 1;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}

final class AuthorizableStubUser implements Authenticatable, Authorizable
{
    /** @param list<string> $permissions */
    public function __construct(private readonly array $permissions) {}

    /** @param  UnitEnum|iterable<mixed>|string  $abilities */
    public function can($abilities, $arguments = []): bool
    {
        return is_string($abilities) && in_array($abilities, $this->permissions, true);
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return 1;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}

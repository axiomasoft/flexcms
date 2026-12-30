<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Panels\Http\Middleware\EnterPackmanPanel;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RevocationDuringOpenTabTest extends TestCase
{
    public function test_revoking_staff_user_immediately_returns_403_on_next_livewire_update(): void
    {
        $container = new Container;
        $staff = new StaffUser;
        $staff->setRawAttributes([
            'id' => '01950000-0000-7000-8000-000000000022',
            'is_active' => true,
            'revoked_at' => null,
        ]);

        $auth = new class($staff) implements AuthFactory, Guard
        {
            public function __construct(public ?Authenticatable $user) {}

            public function guard($name = null): Guard
            {
                return $this;
            }

            public function shouldUse($name): void {}

            public function check(): bool
            {
                return $this->user instanceof Authenticatable;
            }

            public function guest(): bool
            {
                return ! $this->user instanceof Authenticatable;
            }

            public function user(): ?Authenticatable
            {
                return $this->user;
            }

            public function id(): int|string|null
            {
                return $this->user?->getAuthIdentifier();
            }

            /** @param array<array-key, mixed> $credentials */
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
        };
        $container->instance(AuthFactory::class, $auth);

        $middleware = new EnterPackmanPanel($container);

        // Open tab succeeds while user is active.
        $ok = $middleware->handle(
            Request::create('/livewire/update', 'POST'),
            static fn (): Response => new Response('updated', 200),
            'admin',
        );
        self::assertInstanceOf(Response::class, $ok);
        self::assertSame(200, $ok->getStatusCode());

        // Revoke user in another session.
        $staff->setRawAttributes([
            'id' => '01950000-0000-7000-8000-000000000022',
            'is_active' => false,
            'revoked_at' => '2026-12-30T01:00:00Z',
        ]);

        // Next /livewire/update MUST immediately return 403.
        try {
            $middleware->handle(
                Request::create('/livewire/update', 'POST'),
                static fn (): Response => new Response('should-not-run', 200),
                'admin',
            );
            self::fail('Expected 403 after revocation during open tab.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }
}

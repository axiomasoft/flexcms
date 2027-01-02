<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Database\DatabaseConfigFactory;
use Flex\Runtime\Tenancy\ActiveScopeFrame;
use Flex\Runtime\Tenancy\ActiveScopeParticipant;
use Flex\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Runtime\SafeTenantRuntime;

final class ActiveScopeParticipantTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';

    public const string GENERATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string PROFILE = 'laravel-scoped';

    public const string BINDING_CAP = 'tenant:binding-verification';

    private static function selection(): Selection
    {
        return Selection::tenant(
            new IsolationIdentity('account', self::ACCOUNT_ID),
            new ProfileRef(self::PROFILE, 1),
            [],
            new BindingExpectation('account:one', 'v1', self::GENERATION),
        );
    }

    public function test_nested_failure_restores_the_exact_outer_frame_and_final_exit_unbinds_it(): void
    {
        $app = new Container;
        $runtime = self::runtime($app);
        $selection = self::selection();
        $purpose = new Purpose('tenant:http');
        $runtime->run($selection, $purpose, function () use ($app, $runtime, $selection, $purpose): void {
            $outer = $app->make(ActiveScopeFrame::class);
            self::assertSame($runtime->current()->context, $outer->isolation);
            self::assertSame(self::GENERATION, $outer->recoveryGeneration);

            $failure = new RuntimeException('worker failed');
            try {
                $runtime->run($selection, $purpose, function () use ($app, $outer, $failure): never {
                    self::assertNotSame($outer, $app->make(ActiveScopeFrame::class));
                    throw $failure;
                });
                self::fail('The failed job returned normally.');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            }
            self::assertSame($outer, $app->make(ActiveScopeFrame::class));
        });
        self::assertFalse($app->bound(ActiveScopeFrame::class));
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    public function test_a_stale_route_never_replaces_the_active_frame(): void
    {
        $app = new Container;
        $outer = self::runtime($app);
        $selection = self::selection();
        $purpose = new Purpose('tenant:http');
        $outer->run($selection, $purpose, function () use ($app, $selection, $purpose): void {
            $previous = $app->make(ActiveScopeFrame::class);
            $foreign = str_repeat('b', 32);
            foreach ([self::GENERATION, $foreign] as $generation) {
                $runtime = self::runtime($app, $generation, $foreign);
                try {
                    $runtime->run($selection, $purpose, static fn (): never => self::fail('Unverified route was activated.'));
                    self::fail('Recovery generation was not checked.');
                } catch (RecoveryGenerationFence) {
                    self::assertSame($previous, $app->make(ActiveScopeFrame::class));
                    self::assertSame(ContextKind::Missing, $runtime->current()->kind);
                }
            }
        });
        self::assertFalse($app->bound(ActiveScopeFrame::class));
    }

    public function test_independent_runtimes_share_a_container_without_sharing_frames(): void
    {
        $app = new Container;
        $first = self::runtime($app);
        $second = self::runtime($app, frameKey: 'publisher.active');
        $selection = self::selection();
        $purpose = new Purpose('tenant:http');
        $second->run($selection, $purpose, static function () use ($app, $first, $selection, $purpose): void {
            $published = $app->make('publisher.active');
            self::assertInstanceOf(ActiveScopeFrame::class, $published);
            self::assertFalse($app->bound(ActiveScopeFrame::class));
            $first->run($selection, $purpose, static function () use ($app, $published): void {
                self::assertNotSame($published, $app->make(ActiveScopeFrame::class));
                self::assertSame($published, $app->make('publisher.active'));
            });
            self::assertFalse($app->bound(ActiveScopeFrame::class));
        });
        self::assertFalse($app->bound('publisher.active'));
    }

    public function test_a_leaked_transaction_unpublishes_the_frame_and_poisons_the_runtime(): void
    {
        $app = new Container;
        $connection = self::createStub(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $runtime = self::runtime($app, connection: $connection);

        try {
            $runtime->run(self::selection(), new Purpose('tenant:queue'), static fn (): null => null);
            self::fail('An open transaction crossed the worker boundary.');
        } catch (ContextRestoreFailed) {
            self::assertFalse($app->bound(ActiveScopeFrame::class));
        }

        $this->expectException(RuntimePoisoned::class);
        $runtime->current();
    }

    private static function runtime(
        Container $app,
        string $generation = self::GENERATION,
        string $signed = self::GENERATION,
        string $frameKey = ActiveScopeFrame::class,
        ?Connection $connection = null,
    ): SafeTenantRuntime {
        $db = self::createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn($connection instanceof Connection ? ['tenant' => $connection] : []);

        $profiles = [
            self::PROFILE => [
                'version' => 1,
                'modes' => ['tenant'],
                'requiredCapabilities' => [self::BINDING_CAP],
                'bindingCapability' => self::BINDING_CAP,
            ],
        ];
        $verifier = new readonly class implements BindingVerifier
        {
            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                return new VerifiedBinding($input->expected, 'test-binding', $input->expected->routeRevision);
            }
        };
        $resolver = new readonly class($generation, $signed) implements ContextResolver
        {
            public function __construct(private string $generation, private string $signed) {}

            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                $expected = $selection->expectedBinding;
                $identity = $selection->identity;
                assert($expected !== null && $identity !== null);

                $database = new ResourceDescriptor(
                    ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'account', 'username' => 'reader', 'options' => DatabaseConfigFactory::pdoOptions()],
                    'account:', '/tenant/one', '/tenant/one', '/tenant/one',
                    ['recovery_generation' => $this->generation, 'signed_route' => ['recovery_generation' => $this->signed]],
                );
                RecoveryGenerationFence::assertMatches(ActiveScopeParticipantTest::GENERATION, $database->options['recovery_generation']);

                return new ResolvedIsolation(
                    ContextState::active(new IsolationContext($selection->mode, $identity, $selection->expectedProfile, $expected, $selection->extensions)),
                    new FacetBindings([
                        ActiveScopeParticipantTest::BINDING_CAP => new class implements FacetAccess {},
                        'tenant:database' => $database,
                    ]),
                );
            }
        };

        $builder = new CompositionBuilder($profiles, [[
            'id' => 'test:binding-verifier',
            'slot' => 'tenant:binding/default',
            'spiVersion' => 1,
            'service' => $verifier,
            'capabilities' => [self::BINDING_CAP],
        ]]);
        $builder->register(ActiveScopeParticipant::declaration(
            'host:scope',
            $app,
            new ConnectionHygiene($db),
            static function (IsolationContext $scope): void {
                self::assertSame(self::ACCOUNT_ID, $scope->identity->id);
            },
            $frameKey,
        ));

        return new SafeTenantRuntime($resolver, $builder->compile());
    }
}

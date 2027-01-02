<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Contracts\TenantBindingAuthority;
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
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Runtime\SafeTenantRuntime;

/** Test-only single-account host authority replacing removed CellTenantBinding / CellTenantRuntimeFactory. */
final readonly class CellAccount implements AccountIsolationMapper, TenantBindingAuthority
{
    private const string DEFAULT_PROFILE = 'laravel-scoped';

    public const string BINDING_CAPABILITY = 'tenant:binding-verification';

    public function __construct(
        public string $accountId,
        public string $incarnation,
        public string $resourceRef,
        public string $recoveryGeneration,
        private PhysicalBinding $physical,
    ) {}

    public function toSelection(): Selection
    {
        return Selection::tenant(
            new IsolationIdentity('account', $this->accountId),
            new ProfileRef(self::DEFAULT_PROFILE, 1),
            [],
            new BindingExpectation($this->resourceRef, $this->incarnation, $this->recoveryGeneration),
        );
    }

    public function buildRuntime(): SafeTenantRuntime
    {
        $self = $this;
        $profiles = [
            self::DEFAULT_PROFILE => [
                'version' => 1,
                'modes' => ['tenant'],
                'requiredCapabilities' => [self::BINDING_CAPABILITY],
                'bindingCapability' => self::BINDING_CAPABILITY,
            ],
        ];
        $verifier = new readonly class($self) implements BindingVerifier
        {
            public function __construct(private CellAccount $account) {}

            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                if ($input->expected->resourceRef !== $this->account->resourceRef
                    || $input->expected->incarnation !== $this->account->incarnation
                    || $input->expected->routeRevision !== $this->account->recoveryGeneration) {
                    throw new BindingMismatch;
                }

                return new VerifiedBinding($input->expected, 'test-host-binding', $this->account->recoveryGeneration);
            }
        };
        $resolver = new readonly class($self) implements ContextResolver
        {
            public function __construct(private CellAccount $account) {}

            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                $identity = $selection->identity;
                $expected = $selection->expectedBinding;
                if ($selection->mode !== IsolationMode::Tenant || $expected === null
                    || $identity === null || $identity->namespace !== 'account'
                    || $identity->id !== $this->account->accountId) {
                    throw new ContextDenied;
                }
                if ($expected->resourceRef !== $this->account->resourceRef || $expected->incarnation !== $this->account->incarnation) {
                    throw new StaleIncarnation;
                }
                if ($expected->routeRevision !== $this->account->recoveryGeneration) {
                    throw new StaleRoute;
                }

                $isolation = new IsolationContext($selection->mode, $identity, $selection->expectedProfile, $expected, $selection->extensions);

                return new ResolvedIsolation(
                    ContextState::active($isolation),
                    new FacetBindings([CellAccount::BINDING_CAPABILITY => new class implements FacetAccess {}]),
                );
            }
        };

        $services = [[
            'id' => 'test:binding-verifier',
            'slot' => 'tenant:binding/default',
            'spiVersion' => 1,
            'service' => $verifier,
            'capabilities' => [self::BINDING_CAPABILITY],
        ]];

        return new SafeTenantRuntime($resolver, (new CompositionBuilder($profiles, $services))->compile());
    }

    public function verify(PhysicalBinding $binding, TenantContext $context): VerifiedBinding
    {
        if ($binding !== $this->physical || $context->id() !== $this->accountId) {
            throw new ScopeStale('Unexpected binding for the receiver.');
        }

        return new VerifiedBinding(
            new BindingExpectation($binding->bindingId, $binding->accountIncarnation, $this->recoveryGeneration),
            'tenant-postgres',
            $this->recoveryGeneration,
        );
    }

    public function selection(AccountRef $account, ?WorkspaceRef $workspace = null): Selection
    {
        if ($account->id !== $this->accountId || $account->status !== 'active' || $workspace !== null) {
            throw new ContextDenied;
        }

        return $this->toSelection();
    }

    public function context(ContextState $state): ?TenantContext
    {
        $context = $state->context;
        if ($context === null || $context->identity->namespace !== 'account'
            || $context->identity->id !== $this->accountId
            || $context->binding->resourceRef !== $this->resourceRef
            || $context->binding->incarnation !== $this->incarnation
            || $context->binding->routeRevision !== $this->recoveryGeneration) {
            return null;
        }

        return new TenantContext(new AccountRef($this->accountId, 'receiver', 'active', [], []));
    }
}

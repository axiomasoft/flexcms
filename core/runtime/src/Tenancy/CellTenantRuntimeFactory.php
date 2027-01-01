<?php

declare(strict_types=1);

namespace Flex\Runtime\Tenancy;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Runtime\SafeTenantRuntime;
use WeakMap;

/**
 * Product-neutral factory assembling a real SafeTenantRuntime and ContextRequestBoundary
 * bound to a cell process's verified tenant binding.
 */
final class CellTenantRuntimeFactory
{
    public const string BINDING_CAPABILITY = 'tenant:binding-verification';

    public const string ORG_LINK_EXTENSION = 'flex:org_link';

    public const int ORG_LINK_EXTENSION_VERSION = 1;

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string ORG_ID_PATTERN = '/\Aorg_[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/';

    private const string BINDING_VERSION_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,63}\z/';

    /**
     * Build a required ExtensionRef carrying the explicit Flex account-to-org link and binding version.
     */
    public static function orgLinkExtension(string $orgId, string $bindingVersion, ?string $companyId = null): ExtensionRef
    {
        if (preg_match(self::ORG_ID_PATTERN, $orgId) !== 1) {
            throw new InvalidArgumentException('Organization identifier must use the canonical org_ prefix.');
        }
        if (preg_match(self::BINDING_VERSION_PATTERN, $bindingVersion) !== 1) {
            throw new InvalidArgumentException('Binding version must be a non-empty valid version token.');
        }
        $refs = [
            'orgId' => $orgId,
            'bindingVersion' => $bindingVersion,
        ];
        if ($companyId !== null) {
            if (preg_match(self::UUID_PATTERN, $companyId) !== 1) {
                throw new InvalidArgumentException('Company identifier must be a valid UUID.');
            }
            $refs['companyId'] = $companyId;
        }

        return new ExtensionRef(self::ORG_LINK_EXTENSION, self::ORG_LINK_EXTENSION_VERSION, true, $refs);
    }

    /**
     * Attach an explicit account-to-org link extension to a tenant Selection without conflating account and org identities.
     */
    public static function withOrgLink(
        Selection $selection,
        string $orgId,
        string $bindingVersion,
        ?string $companyId = null,
    ): Selection {
        if (! TenantSelectionMode::isTenant($selection) || $selection->identity === null
            || $selection->identity->namespace !== 'account'
            || preg_match(self::UUID_PATTERN, $selection->identity->id) !== 1) {
            throw new InvalidArgumentException('Org link can only be attached to a bound Flex account tenant selection.');
        }
        foreach ($selection->extensions as $extension) {
            if ($extension->type === self::ORG_LINK_EXTENSION) {
                throw new InvalidArgumentException('Selection already carries a flex:org_link extension.');
            }
        }

        return Selection::tenant(
            $selection->identity,
            $selection->expectedProfile,
            [...$selection->extensions, self::orgLinkExtension($orgId, $bindingVersion, $companyId)],
            $selection->expectedBinding,
        );
    }

    /**
     * @param  Closure(): ?CellTenantBinding  $bindingResolver
     * @param  (Closure(Selection, Purpose, CellTenantBinding): ResourceDescriptor)|null  $databaseResolver
     * @param  (Closure(Selection, Purpose, CellTenantBinding): ?array<string, mixed>)|null  $assignmentResolver
     * @param  (Closure(): int)|null  $unixSeconds
     */
    public static function buildRuntime(
        Closure $bindingResolver,
        ?Closure $databaseResolver = null,
        ?ParticipantDeclaration $databaseParticipant = null,
        ?Closure $assignmentResolver = null,
        ?Closure $unixSeconds = null,
    ): SafeTenantRuntime {
        if (($databaseResolver === null) !== ($databaseParticipant === null)) {
            throw new InvalidArgumentException('A database resolver and participant must be supplied together.');
        }
        $profiles = [
            CellTenantBinding::DEFAULT_PROFILE => [
                'version' => 1,
                'modes' => ['tenant'],
                'requiredCapabilities' => [self::BINDING_CAPABILITY],
                'bindingCapability' => self::BINDING_CAPABILITY,
            ],
        ];

        /** @var WeakMap<CellTenantBindingFacet, array{
         *     selection: Selection,
         *     purpose: Purpose,
         *     expected_link: ?array{org_id: string, binding_version: string, company_id: ?string},
         *     assignment: array{account_id: string, org_id: string, binding_version: string, company_id: ?string, resource_ref: ?string, incarnation: ?string, recovery_generation: ?string}
         * }> $resolvedAssignments */
        $resolvedAssignments = new WeakMap;

        $verifier = new class($bindingResolver, $assignmentResolver, $unixSeconds, $resolvedAssignments) implements BindingVerifier
        {
            /**
             * @param  Closure(): ?CellTenantBinding  $bindingResolver
             * @param  (Closure(Selection, Purpose, CellTenantBinding): ?array<string, mixed>)|null  $assignmentResolver
             * @param  (Closure(): int)|null  $unixSeconds
             * @param WeakMap<CellTenantBindingFacet, array{
             *     selection: Selection,
             *     purpose: Purpose,
             *     expected_link: ?array{org_id: string, binding_version: string, company_id: ?string},
             *     assignment: array{account_id: string, org_id: string, binding_version: string, company_id: ?string, resource_ref: ?string, incarnation: ?string, recovery_generation: ?string}
             * }> $resolvedAssignments
             */
            public function __construct(
                private readonly Closure $bindingResolver,
                private readonly ?Closure $assignmentResolver,
                private readonly ?Closure $unixSeconds,
                private readonly WeakMap $resolvedAssignments,
            ) {}

            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                $deployed = ($this->bindingResolver)();
                if ($deployed === null || ! $input->access instanceof CellTenantBindingFacet) {
                    throw new BindingMismatch;
                }
                $actual = $input->access->binding;
                if ($actual->accountId !== $deployed->accountId
                    || $actual->resourceRef !== $input->expected->resourceRef
                    || $actual->incarnation !== $input->expected->incarnation
                    || $actual->recoveryGeneration !== $input->expected->routeRevision
                    || $deployed->resourceRef !== $input->expected->resourceRef
                    || $deployed->incarnation !== $input->expected->incarnation
                    || $deployed->recoveryGeneration !== $input->expected->routeRevision) {
                    throw new BindingMismatch;
                }

                if ($this->assignmentResolver !== null) {
                    $recorded = $this->resolvedAssignments[$input->access] ?? null;
                    if ($recorded === null) {
                        throw new BindingMismatch;
                    }
                    $now = $this->unixSeconds !== null ? ($this->unixSeconds)() : time();
                    try {
                        $current = CellTenantRuntimeFactory::normalizeCurrentAssignment(
                            ($this->assignmentResolver)($recorded['selection'], $recorded['purpose'], $deployed),
                            $deployed,
                            $now,
                        );
                        CellTenantRuntimeFactory::assertAssignmentMatches(
                            $current,
                            $recorded['expected_link'],
                            $deployed,
                            $input->expected,
                        );
                    } catch (TenantFailure) {
                        throw new BindingMismatch;
                    }
                    if ($current['account_id'] !== $recorded['assignment']['account_id']
                        || $current['org_id'] !== $recorded['assignment']['org_id']
                        || $current['binding_version'] !== $recorded['assignment']['binding_version']
                        || $current['company_id'] !== $recorded['assignment']['company_id']) {
                        throw new BindingMismatch;
                    }
                }

                return new VerifiedBinding($input->expected, 'cell-process-binding', $deployed->recoveryGeneration);
            }
        };

        $resolver = new class($bindingResolver, $databaseResolver, $assignmentResolver, $unixSeconds, $resolvedAssignments) implements ContextResolver
        {
            /**
             * @param  Closure(): ?CellTenantBinding  $bindingResolver
             * @param  (Closure(Selection, Purpose, CellTenantBinding): mixed)|null  $databaseResolver
             * @param  (Closure(Selection, Purpose, CellTenantBinding): ?array<string, mixed>)|null  $assignmentResolver
             * @param  (Closure(): int)|null  $unixSeconds
             * @param WeakMap<CellTenantBindingFacet, array{
             *     selection: Selection,
             *     purpose: Purpose,
             *     expected_link: ?array{org_id: string, binding_version: string, company_id: ?string},
             *     assignment: array{account_id: string, org_id: string, binding_version: string, company_id: ?string, resource_ref: ?string, incarnation: ?string, recovery_generation: ?string}
             * }> $resolvedAssignments
             */
            public function __construct(
                private readonly Closure $bindingResolver,
                private readonly ?Closure $databaseResolver,
                private readonly ?Closure $assignmentResolver,
                private readonly ?Closure $unixSeconds,
                private readonly WeakMap $resolvedAssignments,
            ) {}

            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                $identity = $selection->identity;
                $expected = $selection->expectedBinding;
                if ($selection->mode !== IsolationMode::Tenant || $expected === null
                    || $identity === null || $identity->namespace !== 'account'
                    || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $identity->id) !== 1) {
                    throw new ContextDenied;
                }

                $deployed = ($this->bindingResolver)();
                if ($deployed === null) {
                    throw new ContextUnavailable;
                }

                if ($identity->id !== $deployed->accountId) {
                    throw new ContextDenied;
                }
                if ($expected->resourceRef !== $deployed->resourceRef || $expected->incarnation !== $deployed->incarnation) {
                    throw new StaleIncarnation;
                }
                if ($expected->routeRevision !== $deployed->recoveryGeneration) {
                    throw new StaleRoute;
                }

                $expectedLink = CellTenantRuntimeFactory::decodeOrgLinkExtensions($selection);
                $verifiedAssignment = null;
                if ($this->assignmentResolver !== null) {
                    $now = $this->unixSeconds !== null ? ($this->unixSeconds)() : time();
                    $verifiedAssignment = CellTenantRuntimeFactory::normalizeCurrentAssignment(
                        ($this->assignmentResolver)($selection, $purpose, $deployed),
                        $deployed,
                        $now,
                    );
                    CellTenantRuntimeFactory::assertAssignmentMatches($verifiedAssignment, $expectedLink, $deployed, $expected);
                }

                $isolation = new IsolationContext(
                    $selection->mode,
                    $identity,
                    $selection->expectedProfile,
                    $expected,
                    $selection->extensions,
                );

                $bindingFacet = new CellTenantBindingFacet($deployed);
                if ($verifiedAssignment !== null) {
                    $this->resolvedAssignments[$bindingFacet] = [
                        'selection' => $selection,
                        'purpose' => $purpose,
                        'expected_link' => $expectedLink,
                        'assignment' => $verifiedAssignment,
                    ];
                }

                $facets = [CellTenantRuntimeFactory::BINDING_CAPABILITY => $bindingFacet];
                if ($this->databaseResolver !== null) {
                    $database = ($this->databaseResolver)($selection, $purpose, $deployed);
                    if (! $database instanceof ResourceDescriptor) {
                        throw new ContextDenied;
                    }
                    RecoveryGenerationFence::assertMatches($deployed->recoveryGeneration, $database->options['recovery_generation'] ?? null);
                    $facets['tenant:database'] = $database;
                }

                return new ResolvedIsolation(ContextState::active($isolation), new FacetBindings($facets));
            }
        };

        $services = [[
            'id' => 'cell:binding-verifier',
            'slot' => 'tenant:binding/default',
            'spiVersion' => 1,
            'service' => $verifier,
            'capabilities' => [self::BINDING_CAPABILITY],
        ]];

        if ($assignmentResolver !== null) {
            $services[] = [
                'id' => 'cell:org-link-decoder',
                'slot' => 'tenant:extension/'.self::ORG_LINK_EXTENSION.'/'.self::ORG_LINK_EXTENSION_VERSION,
                'spiVersion' => 1,
                'service' => new class implements ExtensionDecoder
                {
                    public function validate(ExtensionRef $reference, PhaseContext $context, Purpose $purpose): void
                    {
                        $candidate = $context->candidate()->context;
                        if ($candidate === null || $candidate->identity->namespace !== 'account') {
                            throw new ContextDenied;
                        }
                        $decoded = CellTenantRuntimeFactory::decodeOrgLinkReference($reference);
                        if ($decoded['org_id'] === $candidate->identity->id) {
                            throw new ContextDenied;
                        }
                    }
                },
                'capabilities' => [],
            ];
        }

        $builder = new CompositionBuilder($profiles, $services);

        if ($databaseParticipant !== null) {
            $builder->register($databaseParticipant);
        }

        return new SafeTenantRuntime($resolver, $builder->compile());
    }

    /**
     * @param  Closure(Request): mixed  $select
     * @param  (Closure(Request, Selection): Selection)|null  $linkResolver
     */
    public static function buildBoundary(
        TenantRuntime $runtime,
        Container $app,
        Closure $select,
        ?Closure $linkResolver = null,
    ): ContextRequestBoundary {
        return new ContextRequestBoundary(
            $runtime,
            $app,
            static function (Request $request) use ($select, $linkResolver): Selection {
                $selection = $select($request);
                if (! TenantSelectionMode::isTenant($selection)) {
                    throw new ScopeRequired;
                }
                if ($linkResolver !== null) {
                    $selection = $linkResolver($request, $selection);
                    if (! TenantSelectionMode::isTenant($selection)) {
                        throw new ScopeRequired;
                    }
                }

                return $selection;
            },
        );
    }

    /**
     * @internal
     *
     * @return ?array{org_id: string, binding_version: string, company_id: ?string}
     */
    public static function decodeOrgLinkExtensions(Selection $selection): ?array
    {
        $decoded = null;
        foreach ($selection->extensions as $extension) {
            if ($extension->type !== self::ORG_LINK_EXTENSION) {
                continue;
            }
            if ($decoded !== null) {
                throw new ContextDenied;
            }
            $decoded = self::decodeOrgLinkReference($extension);
        }

        return $decoded;
    }

    /**
     * @internal
     *
     * @return array{org_id: string, binding_version: string, company_id: ?string}
     */
    public static function decodeOrgLinkReference(ExtensionRef $reference): array
    {
        if ($reference->type !== self::ORG_LINK_EXTENSION
            || $reference->version !== self::ORG_LINK_EXTENSION_VERSION
            || ! $reference->required) {
            throw new ContextDenied;
        }
        $refs = $reference->refs;
        $allowedKeys = ['orgId', 'bindingVersion', 'companyId'];
        if (array_diff(array_keys($refs), $allowedKeys) !== []
            || ! isset($refs['orgId'], $refs['bindingVersion'])
            || preg_match(self::ORG_ID_PATTERN, $refs['orgId']) !== 1
            || preg_match(self::BINDING_VERSION_PATTERN, $refs['bindingVersion']) !== 1) {
            throw new ContextDenied;
        }
        $companyId = $refs['companyId'] ?? null;
        if ($companyId !== null && preg_match(self::UUID_PATTERN, $companyId) !== 1) {
            throw new ContextDenied;
        }

        return [
            'org_id' => $refs['orgId'],
            'binding_version' => $refs['bindingVersion'],
            'company_id' => $companyId,
        ];
    }

    /**
     * @internal
     *
     * @return array{account_id: string, org_id: string, binding_version: string, company_id: ?string, resource_ref: ?string, incarnation: ?string, recovery_generation: ?string}
     */
    public static function normalizeCurrentAssignment(mixed $raw, CellTenantBinding $deployed, int $nowSeconds): array
    {
        if ($raw === null) {
            throw new ContextUnavailable;
        }
        if (! is_array($raw)) {
            throw new ContextDenied;
        }
        if (($raw['revoked'] ?? false) === true
            || ($raw['active'] ?? true) === false
            || ($raw['ambiguous'] ?? false) === true) {
            throw new ContextDenied;
        }
        if (array_key_exists('valid_until', $raw) && $raw['valid_until'] !== null) {
            if (! is_int($raw['valid_until']) || $raw['valid_until'] <= $nowSeconds) {
                throw new ContextDenied;
            }
        }
        $accountId = $raw['account_id'] ?? null;
        $orgId = $raw['org_id'] ?? null;
        $rawVersion = $raw['binding_version'] ?? null;
        $bindingVersion = is_int($rawVersion) && $rawVersion >= 0 ? (string) $rawVersion : $rawVersion;

        if (! is_string($accountId) || preg_match(self::UUID_PATTERN, $accountId) !== 1
            || $accountId !== $deployed->accountId
            || ! is_string($orgId) || preg_match(self::ORG_ID_PATTERN, $orgId) !== 1
            || $orgId === $accountId
            || ! is_string($bindingVersion) || preg_match(self::BINDING_VERSION_PATTERN, $bindingVersion) !== 1) {
            throw new ContextDenied;
        }

        $companyId = $raw['company_id'] ?? null;
        if ($companyId !== null && (! is_string($companyId) || preg_match(self::UUID_PATTERN, $companyId) !== 1)) {
            throw new ContextDenied;
        }

        $resourceRef = self::optionalBindingField($raw['resource_ref'] ?? null);
        $incarnation = self::optionalBindingField($raw['incarnation'] ?? null);
        $recoveryGeneration = self::optionalBindingField($raw['recovery_generation'] ?? null);

        return [
            'account_id' => $accountId,
            'org_id' => $orgId,
            'binding_version' => $bindingVersion,
            'company_id' => $companyId,
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];
    }

    private static function optionalBindingField(mixed $field): ?string
    {
        if ($field === null) {
            return null;
        }
        if (! is_string($field) || $field === '' || strlen($field) > 256 || preg_match('/[\x00-\x1f\x7f]/', $field) === 1) {
            throw new ContextDenied;
        }

        return $field;
    }

    /**
     * @internal
     *
     * @param  array{account_id: string, org_id: string, binding_version: string, company_id: ?string, resource_ref: ?string, incarnation: ?string, recovery_generation: ?string}  $current
     * @param  ?array{org_id: string, binding_version: string, company_id: ?string}  $expectedLink
     */
    public static function assertAssignmentMatches(
        array $current,
        ?array $expectedLink,
        CellTenantBinding $deployed,
        BindingExpectation $expected,
    ): void {
        if ($current['resource_ref'] !== null
            && ($current['resource_ref'] !== $expected->resourceRef || $current['resource_ref'] !== $deployed->resourceRef)) {
            throw new StaleIncarnation;
        }
        if ($current['incarnation'] !== null
            && ($current['incarnation'] !== $expected->incarnation || $current['incarnation'] !== $deployed->incarnation)) {
            throw new StaleIncarnation;
        }
        if ($current['recovery_generation'] !== null
            && ($current['recovery_generation'] !== $expected->routeRevision || $current['recovery_generation'] !== $deployed->recoveryGeneration)) {
            throw new StaleRoute;
        }
        if ($expectedLink !== null) {
            if ($expectedLink['org_id'] !== $current['org_id']) {
                throw new ContextDenied;
            }
            if ($expectedLink['binding_version'] !== $current['binding_version']) {
                throw new StaleRoute;
            }
            if ($expectedLink['company_id'] !== null && $expectedLink['company_id'] !== $current['company_id']) {
                throw new ContextDenied;
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use InvalidArgumentException;
use OutOfBoundsException;
use Packman\Attributes\Internal;
use Tenant\Composition\CompiledComposition;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\SelectionLost;
use Tenant\Exceptions\Context\UnsupportedExtension;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Internal\Composition\ServiceSlots;
use Tenant\Internal\Validation\Validate;

/**
 * @internal Resolves a selection through the host resolver and proves the result matches it:
 * profile, mode, identity, extensions and the expected binding. Also runs the profile's binding
 * verifier and extension decoders. Holds no state, so a failure here never leaves the runtime
 * half-published.
 */
#[Internal]
final readonly class SelectionResolver
{
    /**
     * @var array<string, array{
     *     version: ?int,
     *     modes: array<string, true>,
     *     hasBindingCapability: bool,
     *     bindingCapability: ?CapabilityId,
     *     rawBindingCapability: ?string,
     * }>
     */
    private array $profiles;

    private ?BindingVerifier $bindingVerifier;

    private bool $hasInvalidVerifier;

    /** @var array<string, array<int, ExtensionDecoder>> */
    private array $extensionDecoders;

    public function __construct(private ContextResolver $resolver, CompiledComposition $composition)
    {
        $rawVerifier = $composition->services[ServiceSlots::BINDING_DEFAULT] ?? null;
        $this->bindingVerifier = $rawVerifier instanceof BindingVerifier ? $rawVerifier : null;
        $this->hasInvalidVerifier = $rawVerifier !== null && ! $rawVerifier instanceof BindingVerifier;

        $profiles = [];
        foreach ($composition->profiles as $profileId => $profile) {
            if (! is_array($profile)) {
                continue;
            }
            $modes = [];
            if (is_array($profile['modes'] ?? null)) {
                foreach ($profile['modes'] as $mode) {
                    if (is_string($mode)) {
                        $modes[$mode] = true;
                    }
                }
            }
            $rawCapability = $profile['bindingCapability'] ?? null;
            $hasBindingCapability = $rawCapability !== null;
            $bindingCapability = null;
            $rawBindingCapability = null;
            if (is_string($rawCapability)) {
                try {
                    $bindingCapability = new CapabilityId($rawCapability);
                } catch (InvalidArgumentException) {
                    $rawBindingCapability = $rawCapability;
                }
            }
            $profiles[$profileId] = [
                'version' => is_int($profile['version'] ?? null) ? $profile['version'] : null,
                'modes' => $modes,
                'hasBindingCapability' => $hasBindingCapability,
                'bindingCapability' => $bindingCapability,
                'rawBindingCapability' => $rawBindingCapability,
            ];
        }
        $this->profiles = $profiles;

        $prefixLength = strlen(ServiceSlots::EXTENSION_PREFIX);
        $decoders = [];
        foreach ($composition->services as $slot => $service) {
            if (! $service instanceof ExtensionDecoder || ! str_starts_with($slot, ServiceSlots::EXTENSION_PREFIX)) {
                continue;
            }
            $tail = substr($slot, $prefixLength);
            $slash = strrpos($tail, '/');
            if ($slash === false) {
                continue;
            }
            $type = substr($tail, 0, $slash);
            $versionRaw = substr($tail, $slash + 1);
            if ($type === '' || $versionRaw === '' || ! ctype_digit($versionRaw) || $versionRaw[0] === '0') {
                continue;
            }
            $version = (int) $versionRaw;
            if ((string) $version !== $versionRaw) {
                continue;
            }
            $decoders[$type][$version] = $service;
        }
        $this->extensionDecoders = $decoders;
    }

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        $profile = $this->profiles[$selection->expectedProfile->id] ?? null;
        if ($profile === null || $profile['version'] !== $selection->expectedProfile->version || ! isset($profile['modes'][$selection->mode->value])) {
            throw new UnsupportedProfile;
        }
        $hasBindingCapability = $profile['hasBindingCapability'];
        $hasStringCapability = $profile['bindingCapability'] !== null || $profile['rawBindingCapability'] !== null;
        if ($hasBindingCapability && (! $hasStringCapability || $this->bindingVerifier === null)) {
            throw new TenantFailure('unsupported_capability');
        }
        if ($selection->mode !== IsolationMode::Central && ($this->hasInvalidVerifier || $hasBindingCapability !== ($this->bindingVerifier !== null))) {
            throw new TenantFailure('unsupported_capability');
        }
        foreach ($selection->extensions as $extension) {
            if ($extension->required && ! isset($this->extensionDecoders[$extension->type][$extension->version])) {
                throw new UnsupportedExtension;
            }
        }
        $resolved = $this->resolver->resolve($selection, $purpose);
        if ($selection->mode !== IsolationMode::Central && $hasStringCapability) {
            $capability = $profile['bindingCapability'] ?? new CapabilityId((string) $profile['rawBindingCapability']);
            try {
                $resolved->facets->require($capability);
            } catch (OutOfBoundsException $failure) {
                throw new TenantFailure('unsupported_capability', [$failure]);
            }
        }
        $context = $resolved->context->context;
        if ($selection->mode === IsolationMode::Central) {
            if ($resolved->context->kind !== ContextKind::Central) {
                throw new BindingMismatch;
            }

            return $resolved;
        }
        if ($context === null || $context->mode !== $selection->mode || $selection->identity === null || $context->identity->namespace !== $selection->identity->namespace || $context->identity->id !== $selection->identity->id) {
            throw new BindingMismatch;
        }
        if ($context->profile->id !== $selection->expectedProfile->id || $context->profile->version !== $selection->expectedProfile->version) {
            throw new UnsupportedProfile;
        }
        if (! Validate::sameExtensions($context->extensions, $selection->extensions)) {
            throw new SelectionLost;
        }
        $expected = $selection->expectedBinding;
        if ($expected !== null) {
            if ($expected->resourceRef !== $context->binding->resourceRef || $expected->incarnation !== $context->binding->incarnation) {
                throw new StaleIncarnation;
            }
            if ($expected->routeRevision !== $context->binding->routeRevision) {
                throw new StaleRoute;
            }
        }

        return $resolved;
    }

    public function verifyBinding(Selection $selection, ResolvedIsolation $resolved): void
    {
        if ($selection->mode === IsolationMode::Central) {
            return;
        }
        $profile = $this->profiles[$selection->expectedProfile->id] ?? null;
        $hasBindingCapability = $profile !== null && $profile['hasBindingCapability'];
        if (! $hasBindingCapability && $this->bindingVerifier === null && ! $this->hasInvalidVerifier) {
            return;
        } // Trusted synthetic no-IO resolver profile.
        $capability = $profile['bindingCapability'] ?? null;
        $rawCapability = $profile['rawBindingCapability'] ?? null;
        if (($capability === null && $rawCapability === null) || $this->bindingVerifier === null) {
            throw new TenantFailure('unsupported_capability');
        }
        $expected = $resolved->context->context->binding ?? throw new BindingMismatch;
        $capabilityId = $capability ?? new CapabilityId($rawCapability);
        $proof = $this->bindingVerifier->verify(new BindingVerificationInput($expected, $resolved->facets->require($capabilityId)));
        if ($proof->expected->resourceRef !== $expected->resourceRef || $proof->expected->incarnation !== $expected->incarnation || $proof->expected->routeRevision !== $expected->routeRevision) {
            throw new BindingMismatch;
        }
    }

    public function validateExtensions(Selection $selection, PhaseContext $phase, Purpose $purpose): void
    {
        if ($this->extensionDecoders === [] || $selection->extensions === []) {
            return;
        }
        foreach ($selection->extensions as $extension) {
            $decoder = $this->extensionDecoders[$extension->type][$extension->version] ?? null;
            if ($decoder !== null) {
                $decoder->validate($extension, $phase, $purpose);
            }
        }
    }
}

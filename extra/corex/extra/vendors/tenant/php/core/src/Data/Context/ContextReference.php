<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Api;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;

/**
 * Validated `tenant.context/1` envelope. The raw envelope stays available for codecs; the typed
 * properties (mode, profile, identity, binding, extensions) are what consumers should read.
 */
#[Api(since: '1.0')]
final readonly class ContextReference
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'schema',
        'mode',
        'namespace',
        'isolationId',
        'profileId',
        'profileVersion',
        'resourceRef',
        'incarnation',
        'routeRevision',
        'extensions',
    ];

    /** @var list<string> */
    private const array BINDING_KEYS = [
        'namespace',
        'isolationId',
        'resourceRef',
        'incarnation',
        'routeRevision',
    ];

    /** @var array<string, mixed> */
    public array $envelope;

    public IsolationMode $mode;

    public ProfileRef $profile;

    /** Null for central references. */
    public ?IsolationIdentity $identity;

    /** Null for central references. */
    public ?BindingExpectation $binding;

    /** @var list<ExtensionRef> */
    public array $extensions;

    /** @param array<string, mixed> $envelope */
    public function __construct(array $envelope)
    {
        [$mode, $profile] = self::parseHeader($envelope);
        [$identity, $binding] = self::parseBinding($envelope, $mode, $profile);
        $extensions = self::parseExtensions($envelope, $mode);

        $this->envelope = self::snapshotEnvelope($envelope);
        $this->mode = $mode;
        $this->profile = $profile;
        $this->identity = $identity;
        $this->binding = $binding;
        $this->extensions = $extensions;
    }

    public static function central(ProfileRef $profile): self
    {
        return new self([
            'schema' => 'tenant.context/1',
            'mode' => IsolationMode::Central->value,
            'profileId' => $profile->id,
            'profileVersion' => $profile->version,
            'extensions' => [],
        ]);
    }

    public static function fromContext(IsolationContext $context): self
    {
        $extensions = [];
        foreach ($context->extensions as $extension) {
            $extensions[] = [
                'type' => $extension->type,
                'version' => $extension->version,
                'required' => $extension->required,
                'refs' => $extension->refs,
            ];
        }

        return new self([
            'schema' => 'tenant.context/1',
            'mode' => $context->mode->value,
            'namespace' => $context->identity->namespace,
            'isolationId' => $context->identity->id,
            'profileId' => $context->profile->id,
            'profileVersion' => $context->profile->version,
            'resourceRef' => $context->binding->resourceRef,
            'incarnation' => $context->binding->incarnation,
            'routeRevision' => $context->binding->routeRevision,
            'extensions' => $extensions,
        ]);
    }

    public function toSelection(): Selection
    {
        return match ($this->mode) {
            IsolationMode::Central => Selection::central($this->profile),
            IsolationMode::Single => Selection::single(
                $this->identity ?? throw new LogicException('Single reference is missing identity'),
                $this->extensions,
                $this->binding,
            ),
            IsolationMode::Tenant => Selection::tenant(
                $this->identity ?? throw new LogicException('Tenant reference is missing identity'),
                $this->profile,
                $this->extensions,
                $this->binding,
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array{IsolationMode, ProfileRef}
     */
    private static function parseHeader(array $envelope): array
    {
        if (
            array_diff(array_keys($envelope), self::ALLOWED_KEYS) !== []
            || ($envelope['schema'] ?? null) !== 'tenant.context/1'
            || ! is_string($envelope['mode'] ?? null)
            || ! is_string($envelope['profileId'] ?? null)
            || ! is_int($envelope['profileVersion'] ?? null)
            || ! is_array($envelope['extensions'] ?? null)
            || ! array_is_list($envelope['extensions'])
            || count($envelope['extensions']) > 16
        ) {
            throw new InvalidArgumentException('Invalid context reference');
        }

        $mode = IsolationMode::tryFrom($envelope['mode'])
            ?? throw new InvalidArgumentException('Invalid context reference');

        return [$mode, new ProfileRef($envelope['profileId'], $envelope['profileVersion'])];
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array{?IsolationIdentity, ?BindingExpectation}
     */
    private static function parseBinding(array $envelope, IsolationMode $mode, ProfileRef $profile): array
    {
        if ($mode === IsolationMode::Central) {
            foreach (self::BINDING_KEYS as $key) {
                if (array_key_exists($key, $envelope)) {
                    throw new InvalidArgumentException('Central reference contains identity');
                }
            }

            return [null, null];
        }

        foreach (self::BINDING_KEYS as $key) {
            if (! is_string($envelope[$key] ?? null)) {
                throw new InvalidArgumentException('Missing reference binding');
            }
        }

        /** @var string $namespace */
        $namespace = $envelope['namespace'];
        /** @var string $isolationId */
        $isolationId = $envelope['isolationId'];
        /** @var string $resourceRef */
        $resourceRef = $envelope['resourceRef'];
        /** @var string $incarnation */
        $incarnation = $envelope['incarnation'];
        /** @var string $routeRevision */
        $routeRevision = $envelope['routeRevision'];

        $identity = new IsolationIdentity($namespace, $isolationId);
        $binding = new BindingExpectation($resourceRef, $incarnation, $routeRevision);
        if ($mode === IsolationMode::Single) {
            $single = ProfileRef::single();
            if ($profile->id !== $single->id || $profile->version !== $single->version) {
                throw new InvalidArgumentException('Invalid single profile');
            }
        }

        return [$identity, $binding];
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return list<ExtensionRef>
     */
    private static function parseExtensions(array $envelope, IsolationMode $mode): array
    {
        /** @var list<mixed> $raw */
        $raw = $envelope['extensions'];
        if ($mode === IsolationMode::Central) {
            if ($raw !== []) {
                throw new InvalidArgumentException('Central reference contains extensions');
            }

            return [];
        }

        $seen = [];
        $extensions = [];
        foreach ($raw as $extension) {
            if (
                ! is_array($extension)
                || array_diff(array_keys($extension), ['type', 'version', 'required', 'refs']) !== []
                || ! is_string($extension['type'] ?? null)
                || ! is_int($extension['version'] ?? null)
                || ! is_bool($extension['required'] ?? null)
                || ! is_array($extension['refs'] ?? null)
            ) {
                throw new InvalidArgumentException('Invalid extension');
            }
            /** @var array<string, string> $refs ExtensionRef validates all keys and values via Validate::refs(). */
            $refs = $extension['refs'];
            $ref = new ExtensionRef($extension['type'], $extension['version'], $extension['required'], $refs);
            if (isset($seen[$ref->type])) {
                throw new InvalidArgumentException('Duplicate extension');
            }
            $seen[$ref->type] = true;
            $extensions[] = $ref;
        }

        return $extensions;
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    private static function snapshotEnvelope(array $envelope): array
    {
        $snapshot = [];
        foreach ($envelope as $key => $value) {
            if ($key !== 'extensions') {
                $snapshot[$key] = $value;

                continue;
            }
            $extensions = [];
            /** @var list<array<string, mixed>> $rawExtensions */
            $rawExtensions = $value;
            foreach ($rawExtensions as $extension) {
                $copy = [];
                foreach ($extension as $extKey => $extValue) {
                    if ($extKey !== 'refs') {
                        $copy[$extKey] = $extValue;

                        continue;
                    }
                    $refs = [];
                    /** @var array<string, string> $rawRefs */
                    $rawRefs = $extValue;
                    foreach ($rawRefs as $refKey => $refValue) {
                        $refs[$refKey] = $refValue;
                    }
                    $copy['refs'] = $refs;
                }
                $extensions[] = $copy;
            }
            $snapshot['extensions'] = $extensions;
        }

        return $snapshot;
    }
}

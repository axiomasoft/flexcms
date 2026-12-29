<?php

declare(strict_types=1);

namespace Tenant\Laravel\Queue;

use Closure;
use Illuminate\Contracts\Queue\Job;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Config\Data\SecretRef;
use SensitiveParameter;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\TenantFailure;
use Throwable;

/**
 * Immutable host-owned allowlists and callbacks. Signing material never enters payloads.
 *
 * @phpstan-type HandlerRegistration array{producer: string, purposes: list<string>, extensions: list<string>, admit: Closure(array<string, scalar|null>, Purpose): void, handle: Closure(array<string, scalar|null>, Job): void, failed?: Closure(array<string, scalar|null>, Throwable): void}
 */
#[Api(since: '1.0')]
final readonly class QueueRegistry
{
    private SecretRef $key;

    /** @var list<SecretRef> */
    private array $verificationKeys;

    /** @var list<string> */
    public array $namespaces;

    /** @var array<string, array{version: int, modes: list<string>}> */
    public array $profiles;

    /** @var array<string, array{version: int, refs: list<string>}> */
    public array $extensions;

    /** @var array<string, HandlerRegistration> */
    public array $handlers;

    /** @var list<string> */
    public array $centralJobs;

    /**
     * @param  list<string>  $namespaces
     * @param  array<string, array{version: int, modes: list<string>}>  $profiles
     * @param  array<string, array{version: int, refs: list<string>}>  $extensions
     * @param  array<string, HandlerRegistration>  $handlers
     * @param  list<string>  $centralJobs  Exact framework class@method entries, trusted broker only.
     * @param  list<string>  $verificationKeys  Additional keys accepted during HMAC verification for key rotation.
     */
    public function __construct(
        array $namespaces,
        array $profiles,
        array $extensions,
        array $handlers,
        #[SensitiveParameter] string $key,
        public ProfileRef $centralProfile,
        array $centralJobs = [],
        #[SensitiveParameter] array $verificationKeys = [],
    ) {
        if (strlen($key) < 32) {
            throw new InvalidArgumentException('Queue signing key must be at least 32 bytes');
        }
        $this->key = new SecretRef($key);
        $this->verificationKeys = self::normalizeVerificationKeys($verificationKeys);
        // Rebuild every declared field by value: readonly arrays can otherwise
        // retain references to mutable host configuration after registration.
        $this->namespaces = self::normalizeStrings($namespaces, 'namespaces');
        $this->centralJobs = self::normalizeStrings($centralJobs, 'centralJobs');
        $this->profiles = self::normalizeProfiles($profiles);
        $this->extensions = self::normalizeExtensions($extensions);
        $this->handlers = self::normalizeHandlers($handlers);
    }

    /**
     * @param  array<mixed>  $keys
     * @return list<SecretRef>
     */
    private static function normalizeVerificationKeys(#[SensitiveParameter] array $keys): array
    {
        if (! array_is_list($keys)) {
            throw new InvalidArgumentException('Queue verification keys must be a list of strings');
        }

        $result = [];
        foreach ($keys as $candidate) {
            if (! is_string($candidate) || strlen($candidate) < 32) {
                throw new InvalidArgumentException('Queue verification keys must be strings of at least 32 bytes');
            }
            $result[] = new SecretRef($candidate);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'key' => '[redacted]',
            'verificationKeys' => sprintf('[%d redacted]', count($this->verificationKeys)),
            'namespaces' => $this->namespaces,
            'profiles' => $this->profiles,
            'extensions' => $this->extensions,
            'handlers' => array_keys($this->handlers),
            'centralProfile' => $this->centralProfile,
            'centralJobs' => $this->centralJobs,
        ];
    }

    /**
     * @return list<string>
     */
    private static function normalizeStrings(mixed $values, string $field): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('Queue %s must be a list of strings', $field));
        }

        $result = [];
        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('Queue %s entries must be non-empty strings', $field));
            }
            $result[] = $value;
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $profiles
     * @return array<string, array{version: int, modes: list<string>}>
     */
    private static function normalizeProfiles(array $profiles): array
    {
        $snapshots = [];
        foreach ($profiles as $id => $profile) {
            if (! is_string($id) || $id === '' || ! is_array($profile)) {
                throw new InvalidArgumentException('Invalid queue profile declaration');
            }
            $version = $profile['version'] ?? null;
            if (! is_int($version) || $version < 1) {
                throw new InvalidArgumentException('Invalid queue profile version');
            }
            $modes = self::normalizeStrings($profile['modes'] ?? null, 'profile modes');
            if ($modes === []) {
                throw new InvalidArgumentException('Queue profile modes must not be empty');
            }
            foreach ($modes as $mode) {
                if (IsolationMode::tryFrom($mode) === null) {
                    throw new InvalidArgumentException('Invalid queue profile mode');
                }
            }
            $snapshots[$id] = ['version' => $version, 'modes' => $modes];
        }

        return $snapshots;
    }

    /**
     * @param  array<mixed>  $extensions
     * @return array<string, array{version: int, refs: list<string>}>
     */
    private static function normalizeExtensions(array $extensions): array
    {
        $snapshots = [];
        foreach ($extensions as $type => $extension) {
            if (! is_string($type) || $type === '' || ! is_array($extension)) {
                throw new InvalidArgumentException('Invalid queue extension declaration');
            }
            $version = $extension['version'] ?? null;
            if (! is_int($version) || $version < 1) {
                throw new InvalidArgumentException('Invalid queue extension version');
            }
            $refs = self::normalizeStrings($extension['refs'] ?? null, 'extension refs');
            sort($refs, SORT_STRING);
            $snapshots[$type] = ['version' => $version, 'refs' => $refs];
        }

        return $snapshots;
    }

    /**
     * @param  array<mixed>  $handlers
     * @return array<string, HandlerRegistration>
     */
    private static function normalizeHandlers(array $handlers): array
    {
        $snapshots = [];
        foreach ($handlers as $id => $handler) {
            if (! is_string($id) || $id === '' || ! is_array($handler)) {
                throw new InvalidArgumentException('Invalid queue handler declaration');
            }
            $producer = $handler['producer'] ?? null;
            $admit = $handler['admit'] ?? null;
            $handle = $handler['handle'] ?? null;
            if (! is_string($producer) || $producer === '' || ! $admit instanceof Closure || ! $handle instanceof Closure) {
                throw new InvalidArgumentException('Invalid queue handler callbacks or producer');
            }

            /** @var Closure(array<string, scalar|null>, Purpose): void $admit */
            /** @var Closure(array<string, scalar|null>, Job): void $handle */
            $snapshot = [
                'producer' => $producer,
                'purposes' => self::normalizeStrings($handler['purposes'] ?? null, 'handler purposes'),
                'extensions' => self::normalizeStrings($handler['extensions'] ?? null, 'handler extensions'),
                'admit' => $admit,
                'handle' => $handle,
            ];
            if (array_key_exists('failed', $handler) && $handler['failed'] !== null) {
                if (! $handler['failed'] instanceof Closure) {
                    throw new InvalidArgumentException('Invalid queue handler failed callback');
                }
                /** @var Closure(array<string, scalar|null>, Throwable): void $failed */
                $failed = $handler['failed'];
                $snapshot['failed'] = $failed;
            }
            $snapshots[$id] = $snapshot;
        }

        return $snapshots;
    }

    public function sign(string $bytes): string
    {
        return hash_hmac('sha256', $bytes, $this->key->reveal());
    }

    public function verifySignature(string $bytes, string $signature): bool
    {
        if (hash_equals($this->sign($bytes), $signature)) {
            return true;
        }

        return array_any($this->verificationKeys, fn (SecretRef $verificationKey): bool => hash_equals(hash_hmac('sha256', $bytes, $verificationKey->reveal()), $signature));
    }

    public function selection(ContextReference $reference, ?string $handler = null): Selection
    {
        $p = $reference->profile;
        $profile = $this->profiles[$p->id] ?? null;
        if ($profile === null || $profile['version'] !== $p->version || ! in_array($reference->mode->value, $profile['modes'], true)) {
            throw new TenantFailure('unsupported_profile');
        }
        if ($reference->mode === IsolationMode::Central) {
            return Selection::central($p);
        }
        $id = $reference->identity;
        $binding = $reference->binding;
        if ($id === null || $binding === null || ! in_array($id->namespace, $this->namespaces, true)) {
            throw new TenantFailure('denied');
        }
        $refs = [];
        foreach ($reference->extensions as $ref) {
            $registered = $this->extensions[$ref->type] ?? null;
            $allowed = $registered !== null && $registered['version'] === $ref->version && ($handler === null || in_array($ref->type.'/'.$ref->version, $this->handlers[$handler]['extensions'] ?? [], true));
            if (! $allowed) {
                if ($ref->required) {
                    throw new TenantFailure('unsupported_extension');
                }

                continue;
            }
            $keys = array_keys($ref->refs);
            $expected = $registered['refs'];
            if ($keys !== $expected) {
                if (count($keys) !== count($expected)) {
                    throw new TenantFailure('unsupported_extension');
                }
                sort($keys, SORT_STRING);
                if ($keys !== $expected) {
                    throw new TenantFailure('unsupported_extension');
                }
            }
            $refs[] = $ref;
        }

        return $reference->mode === IsolationMode::Single ? Selection::single($id, $refs, $binding) : Selection::tenant($id, $p, $refs, $binding);
    }

    public function authorize(string $producer, string $handler, Purpose $purpose): void
    {
        $entry = $this->handlers[$handler] ?? null;
        if ($entry === null || $entry['producer'] !== $producer || ! in_array($purpose->id, $entry['purposes'], true)) {
            throw new TenantFailure('denied');
        }
    }

    /** @param array<string, scalar|null> $data */
    public function admit(string $producer, string $handler, Purpose $purpose, array $data): void
    {
        $this->authorize($producer, $handler, $purpose);
        $entry = $this->handlers[$handler];
        ($entry['admit'])($data, $purpose);
    }

    /** @param array<string, scalar|null> $data */
    public function handle(string $handler, array $data, Job $job): void
    {
        if (! isset($this->handlers[$handler])) {
            throw new TenantFailure('denied');
        }

        ($this->handlers[$handler]['handle'])($data, $job);
    }

    /** @param array<string, scalar|null> $data */
    public function failed(string $handler, array $data, Throwable $error): void
    {
        if (isset($this->handlers[$handler]['failed'])) {
            ($this->handlers[$handler]['failed'])($data, $error);
        }
    }
}

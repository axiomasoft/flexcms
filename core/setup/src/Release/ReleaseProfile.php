<?php

declare(strict_types=1);

namespace Flex\Setup\Release;

use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\InstallFailure;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Contracts\Foundation\Application;

/**
 * The composition of one release, read from `bootstrap/plan.json`.
 *
 * The signed release manifest pins the digest of this file (`packageSetDigest`), and the file pins the
 * Composer lock and the schema map, so one signature covers everything `flex:schema` acts on.
 */
final readonly class ReleaseProfile implements ProfileRuntimeContext
{
    public const string FILE = 'plan.json';

    public const string REGISTRY_FILE = 'registry.json';

    public const string SCHEMA_MAP_FILE = 'schema-map.json';

    /**
     * @param  list<string>  $providers
     * @param  array<string, class-string>  $modules
     * @param  array<string, string>  $writers
     * @param  array<string, mixed>  $permissions
     * @param  list<string>  $capabilities
     */
    public function __construct(
        private Application $app,
        private string $profile,
        private string $releaseId,
        private string $lock,
        private string $schemaMap,
        private array $providers,
        private array $modules,
        private array $writers = [],
        private array $permissions = [],
        private array $capabilities = [],
    ) {}

    /**
     * @param  string  $directory  `bootstrap/` in a release tree.
     * @param  string  $pin  Digest from the signed release manifest. Only a production host requires it.
     *
     * @throws InstallFailure
     */
    public static function load(Application $app, string $directory, string $pin): self
    {
        $raw = @file_get_contents($directory.'/'.self::FILE);
        if (! is_string($raw)) {
            throw new InstallFailure('profile_missing');
        }
        InstallFailure::check($pin !== '' || $app->environment('production') !== true, 'profile_unpinned');
        InstallFailure::check($pin === '' || hash_equals($pin, hash('sha256', $raw)), 'profile_digest_mismatch');

        $data = Json::decodeStrict($raw);
        InstallFailure::check(is_array($data), 'profile_shape');
        $release = is_array($data['release'] ?? null) ? $data['release'] : [];
        /** @var array<string, class-string> $modules */
        $modules = self::strings($data['modules'] ?? null);

        return new self(
            app: $app,
            profile: self::text($data['profile'] ?? null),
            releaseId: self::text($release['id'] ?? null),
            lock: self::digest($data['lock'] ?? null),
            schemaMap: self::digest($data['schemaMap'] ?? null),
            providers: array_values(self::strings($data['providers'] ?? null)),
            modules: $modules,
            writers: self::strings($data['writers'] ?? []),
            permissions: self::map($data['permissions'] ?? []),
            capabilities: array_values(self::strings($data['capabilities'] ?? [])),
        );
    }

    public function profile(): string
    {
        return $this->profile;
    }

    public function providers(): array
    {
        return $this->providers;
    }

    public function modules(): array
    {
        return $this->modules;
    }

    /** The schema map of a built release lists every set itself, so no package-level delta remains. */
    public function schemaModules(): array
    {
        return [];
    }

    public function release(): array
    {
        return ['id' => $this->releaseId];
    }

    public function lock(): string
    {
        return $this->lock;
    }

    public function schemaMap(): string
    {
        return $this->schemaMap;
    }

    public function writers(): array
    {
        return $this->writers;
    }

    public function permissions(): array
    {
        return $this->permissions;
    }

    public function hasCapability(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function assertConsistent(): void
    {
        foreach ($this->providers as $provider) {
            InstallFailure::check($this->app->getProviders($provider) !== [], 'profile_provider_missing');
        }
    }

    private static function text(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InstallFailure('profile_shape');
        }

        return $value;
    }

    private static function digest(mixed $value): string
    {
        $digest = self::text($value);
        InstallFailure::check(Json::isLowerHex($digest, 64), 'profile_shape');

        return $digest;
    }

    /** @return array<string, string> */
    private static function strings(mixed $value): array
    {
        $result = [];
        foreach (self::map($value) as $key => $item) {
            $result[$key] = self::text($item);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InstallFailure('profile_shape');
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }
}

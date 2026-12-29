<?php

declare(strict_types=1);

namespace FlexCMS\Release\Support;

use RuntimeException;

final readonly class ProfileBootPlan
{
    /**
     * @param  list<string>  $providers
     * @param  array<string, class-string>  $modules
     * @param  array<string, mixed>  $permissions
     * @param  array<string, string>  $writers
     * @param  array<string, int>  $schemaModules
     * @param  array<string, mixed>  $release
     */
    public function __construct(
        public string $profile,
        public array $providers,
        public array $modules,
        public array $permissions,
        public array $writers,
        public string $lock,
        public string $schemaMap = '',
        public array $schemaModules = [],
        public array $release = [],
    ) {}

    public static function fromVerifiedFile(string $path): self
    {
        $bytes = file_get_contents($path);
        if ($bytes === false || ! hash_equals((string) getenv('PROFILE_PLAN_SHA256'), hash('sha256', $bytes))) {
            throw new RuntimeException('boot plan digest');
        }

        $decoded = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('boot plan payload');
        }

        return new self(...$decoded);
    }

    /** @return list<string> */
    public function providers(): array
    {
        return $this->providers;
    }

    /** @return array<string, class-string> */
    public function modules(): array
    {
        return $this->modules;
    }

    /** @return array<string, mixed> */
    public function permissions(): array
    {
        return $this->permissions;
    }

    public function assertProfile(string $profile): void
    {
        if ($profile !== $this->profile || ! in_array($profile, ['cms', 'store', 'store-enterprise', 'agency', 'studio'], true)) {
            throw new RuntimeException("unexpected profile $profile");
        }
    }
}

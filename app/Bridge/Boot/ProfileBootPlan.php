<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use RuntimeException;

final readonly class ProfileBootPlan
{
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
        if (! hash_equals((string) getenv('PROFILE_PLAN_SHA256'), hash('sha256', $bytes))) {
            throw new RuntimeException('boot plan digest');
        }

        return new self(...json_decode($bytes, true, flags: JSON_THROW_ON_ERROR));
    }

    public function providers(): array
    {
        return $this->providers;
    }

    public function modules(): array
    {
        return $this->modules;
    }

    public function permissions(): array
    {
        return $this->permissions;
    }

    public function assertProfile(string $profile): void
    {
        if ($profile !== $this->profile || ! in_array($profile, ['cms', 'store', 'studio'], true)) {
            throw new RuntimeException("unexpected profile $profile");
        }
    }
}

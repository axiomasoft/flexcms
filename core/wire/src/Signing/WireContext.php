<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Wire\WireError;

final readonly class WireContext
{
    public const string UUID_V7 = UuidV7::PATTERN;

    private function __construct(
        public string $accountId,
        public string $incarnation,
        public ?string $scopeId,
        public ScopeMode $scopeMode,
        public string $actorId,
        public ?string $activeRoleId,
        public ?string $activeRoleSlug,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgEpoch,
        public string $issuerCell,
        public string $audienceCell,
        public int $issuedAtUnixMs,
        public string $nonce,
        public int $hopCount,
        private string $scopeIdClaim = 'scope_id',
        private string $scopeModeClaim = 'scope_mode',
    ) {}

    /** @param array<array-key, mixed> $claims */
    public static function fromClaims(
        array $claims,
        WireHeaderConfig $config,
        bool $accountLevel = false,
        bool $isResponse = false,
    ): self {
        if (count($claims) !== 16) {
            throw self::invalid();
        }
        $issuer = self::requiredString($claims, 'issuer_cell', '/\A[a-z][a-z0-9-]*\z/');
        $audience = self::requiredString($claims, 'audience_cell', '/\A[a-z][a-z0-9-]*\z/');
        if (! in_array($issuer, $config->cells, true) || ! in_array($audience, $config->cells, true)) {
            throw self::invalid();
        }

        $scopeId = self::nullableUuidV7($claims, $config->scopeIdClaim);
        $roleId = self::nullableUuidV7($claims, 'active_role_id');
        $roleSlug = self::nullableString($claims, 'active_role_slug', '/\A[a-z][a-z0-9_]{1,63}\z/');
        $accountLevelPeer = $isResponse ? $issuer === $config->controlPlaneCell : $audience === $config->controlPlaneCell;
        if (($scopeId === null || $roleId === null || $roleSlug === null)
            && (! $accountLevel || ! $accountLevelPeer)
        ) {
            throw self::invalid();
        }
        if (($roleId === null) !== ($roleSlug === null)) {
            throw self::invalid();
        }

        return new self(
            self::requiredUuidV7($claims, 'account_id'),
            self::requiredString($claims, 'incarnation', '/\A[A-Za-z0-9:._-]{1,128}\z/'),
            $scopeId,
            ScopeMode::tryFrom(self::requiredString($claims, $config->scopeModeClaim, '/\A[a-z_]+\z/')) ?? throw self::invalid(),
            self::requiredUuidV7($claims, 'actor_id'),
            $roleId,
            $roleSlug,
            self::integer($claims, 'role_revision'),
            self::integer($claims, 'policy_epoch', 1),
            self::integer($claims, 'access_epoch'),
            self::integer($claims, 'org_epoch'),
            $issuer,
            $audience,
            self::integer($claims, 'issued_at_unix_ms'),
            self::requiredString($claims, 'nonce', '/\A[0-9a-f]{16,32}\z/'),
            self::integer($claims, 'hop_count', 0, 2),
            $config->scopeIdClaim,
            $config->scopeModeClaim,
        );
    }

    /** @return array<string, int|string|null> */
    public function claims(?WireHeaderConfig $config = null): array
    {
        $scopeIdKey = $config->scopeIdClaim ?? $this->scopeIdClaim;
        $scopeModeKey = $config->scopeModeClaim ?? $this->scopeModeClaim;

        return [
            'account_id' => $this->accountId,
            'incarnation' => $this->incarnation,
            $scopeIdKey => $this->scopeId,
            $scopeModeKey => $this->scopeMode->value,
            'actor_id' => $this->actorId,
            'active_role_id' => $this->activeRoleId,
            'active_role_slug' => $this->activeRoleSlug,
            'role_revision' => $this->roleRevision,
            'policy_epoch' => $this->policyEpoch,
            'access_epoch' => $this->accessEpoch,
            'org_epoch' => $this->orgEpoch,
            'issuer_cell' => $this->issuerCell,
            'audience_cell' => $this->audienceCell,
            'issued_at_unix_ms' => $this->issuedAtUnixMs,
            'nonce' => $this->nonce,
            'hop_count' => $this->hopCount,
        ];
    }

    /** @param array<array-key, mixed> $claims */
    private static function requiredUuidV7(array $claims, string $key): string
    {
        return self::nullableUuidV7($claims, $key) ?? throw self::invalid();
    }

    /** @param array<array-key, mixed> $claims */
    private static function nullableUuidV7(array $claims, string $key): ?string
    {
        if (! array_key_exists($key, $claims)) {
            throw self::invalid();
        }
        $value = $claims[$key];
        if ($value !== null && (! is_string($value) || ! UuidV7::isValid($value))) {
            throw self::invalid();
        }

        return $value;
    }

    /** @param array<array-key, mixed> $claims */
    private static function requiredString(array $claims, string $key, string $pattern): string
    {
        return self::nullableString($claims, $key, $pattern) ?? throw self::invalid();
    }

    /** @param array<array-key, mixed> $claims */
    private static function nullableString(array $claims, string $key, string $pattern): ?string
    {
        if (! array_key_exists($key, $claims)) {
            throw self::invalid();
        }
        $value = $claims[$key];
        if ($value !== null && (! is_string($value) || preg_match($pattern, $value) !== 1)) {
            throw self::invalid();
        }

        return $value;
    }

    /** @param array<array-key, mixed> $claims */
    private static function integer(array $claims, string $key, int $min = 0, int $max = 9_007_199_254_740_991): int
    {
        $value = $claims[$key] ?? null;
        if (! is_int($value) || $value < $min || $value > $max) {
            throw self::invalid();
        }

        return $value;
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_context', 401, 'Invalid Wire context claims.');
    }
}

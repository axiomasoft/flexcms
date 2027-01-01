<?php

declare(strict_types=1);

namespace Flex\Identity\Tokens;

use DateTimeImmutable;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Identity\Models\StaffUser;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stores and authenticates SHA-256-hashed bearer tokens bound to a delegating StaffUser
 * and an explicit `agent_client_id`. Plaintext tokens are returned once at issuance and never persisted.
 */
final readonly class AgentTokenStore
{
    public const string TOKEN_PREFIX = 'flx_mcp_';

    public function __construct(
        private DatabaseManager $db,
    ) {}

    /**
     * @param  list<string>  $abilities
     */
    public function issue(
        string $installationId,
        StaffUser $delegatingUser,
        string $agentClientId,
        string $name = '',
        array $abilities = ['*'],
        ?DateTimeImmutable $expiresAt = null,
    ): IssuedAgentToken {
        $normalizedInstallation = strtolower(trim($installationId));
        if (! Str::isUuid($normalizedInstallation)) {
            throw new InvalidArgumentException('Installation id must be a valid UUID.');
        }

        if (strtolower($delegatingUser->installation_id) !== $normalizedInstallation) {
            throw new InvalidArgumentException('Delegating staff user belongs to a different installation.');
        }

        $clientId = trim($agentClientId);
        if ($clientId === '' || strlen($clientId) > 128) {
            throw new InvalidArgumentException('Agent client id must be between 1 and 128 characters.');
        }

        $normalizedAbilities = self::normalizeAbilities($abilities);
        if ($normalizedAbilities === []) {
            throw new InvalidArgumentException('Agent token requires at least one ability.');
        }

        $label = trim($name) !== '' ? substr(trim($name), 0, 160) : $clientId;
        $tokenId = (string) Str::uuid7();
        $plain = self::TOKEN_PREFIX.bin2hex(random_bytes(32));
        $hash = hash('sha256', $plain);
        $now = new DateTimeImmutable;

        $this->db->connection()->table('idn_agent_tokens')->insert([
            'id' => $tokenId,
            'installation_id' => $normalizedInstallation,
            'user_id' => $delegatingUser->id,
            'agent_client_id' => $clientId,
            'name' => $label,
            'token_hash' => $hash,
            'abilities' => json_encode($normalizedAbilities, JSON_THROW_ON_ERROR),
            'expires_at' => $expiresAt?->format(DateTimeImmutable::ATOM),
            'revoked_at' => null,
            'created_at' => $now->format(DateTimeImmutable::ATOM),
            'updated_at' => $now->format(DateTimeImmutable::ATOM),
        ]);

        return new IssuedAgentToken(
            token: new AgentToken(
                id: $tokenId,
                installationId: $normalizedInstallation,
                userId: $delegatingUser->id,
                agentClientId: $clientId,
                name: $label,
                abilities: $normalizedAbilities,
                expiresAt: $expiresAt,
            ),
            plainTextToken: $plain,
        );
    }

    public function authenticate(
        string $plainTextToken,
        string $installationId,
        ?string $tenantId = null,
    ): ?AccessPrincipal {
        $normalizedInstallation = strtolower(trim($installationId));
        if ($normalizedInstallation === '' || ! str_starts_with($plainTextToken, self::TOKEN_PREFIX)) {
            return null;
        }

        $body = substr($plainTextToken, strlen(self::TOKEN_PREFIX));
        if (preg_match('/\A[0-9a-f]{64}\z/D', $body) !== 1) {
            return null;
        }

        $hash = hash('sha256', $plainTextToken);
        $row = $this->db->connection()->table('idn_agent_tokens')
            ->where('token_hash', $hash)
            ->where('installation_id', $normalizedInstallation)
            ->first(['id', 'user_id', 'agent_client_id', 'abilities', 'expires_at', 'revoked_at']);

        if (! is_object($row)) {
            return null;
        }

        if (($row->revoked_at ?? null) !== null) {
            return null;
        }

        if (is_string($row->expires_at ?? null) && $row->expires_at !== '') {
            $expiresAt = new DateTimeImmutable($row->expires_at);
            if ($expiresAt <= new DateTimeImmutable) {
                return null;
            }
        }

        $userId = is_string($row->user_id ?? null) ? $row->user_id : '';
        $tokenId = is_string($row->id ?? null) ? $row->id : '';
        $agentClientId = is_string($row->agent_client_id ?? null) ? trim($row->agent_client_id) : '';
        if ($userId === '' || $tokenId === '' || $agentClientId === '') {
            return null;
        }

        $staff = StaffUser::query()
            ->where('id', $userId)
            ->where('installation_id', $normalizedInstallation)
            ->first();

        if (! $staff instanceof StaffUser || ! $staff->mayAct()) {
            return null;
        }

        $rawAbilities = $row->abilities ?? null;
        if (is_string($rawAbilities)) {
            $decoded = json_decode($rawAbilities, true);
            $rawAbilities = is_array($decoded) ? $decoded : [];
        }
        $abilities = is_array($rawAbilities) ? self::normalizeAbilities($rawAbilities) : [];
        if ($abilities === []) {
            return null;
        }

        return AccessPrincipal::aiAgent(
            id: $tokenId,
            agentClientId: $agentClientId,
            delegatingUserId: $staff->id,
            tenantId: $tenantId,
            abilities: $abilities,
        );
    }

    public function revoke(string $installationId, string $tokenId): bool
    {
        $now = (new DateTimeImmutable)->format(DateTimeImmutable::ATOM);
        $updated = $this->db->connection()->table('idn_agent_tokens')
            ->where('installation_id', strtolower(trim($installationId)))
            ->where('id', strtolower(trim($tokenId)))
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);

        return $updated > 0;
    }

    /**
     * @param  array<mixed>  $abilities
     * @return list<string>
     */
    private static function normalizeAbilities(array $abilities): array
    {
        // A malformed list invalidates the whole token, including any wildcard it contains.
        if (! array_is_list($abilities)) {
            return [];
        }

        $out = [];
        foreach ($abilities as $ability) {
            if (! is_string($ability) || trim($ability) === '') {
                return [];
            }
            $out[] = trim($ability);
        }

        return array_values(array_unique($out));
    }
}

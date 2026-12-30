<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use InvalidArgumentException;

final readonly class WireHeaderConfig
{
    private const array RESERVED_CLAIMS = [
        'account_id',
        'incarnation',
        'actor_id',
        'active_role_id',
        'active_role_slug',
        'role_revision',
        'policy_epoch',
        'access_epoch',
        'org_epoch',
        'issuer_cell',
        'audience_cell',
        'issued_at_unix_ms',
        'nonce',
        'hop_count',
    ];

    /** @param non-empty-list<string> $cells */
    public function __construct(
        public string $prefix,
        public string $localCell,
        public array $cells,
        public string $controlPlaneCell,
        public string $signatureSuffix = 'Signature',
        public string $scopeIdClaim = 'scope_id',
        public string $scopeModeClaim = 'scope_mode',
    ) {
        if (
            preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,63}\z/', $prefix) !== 1
            || ! in_array($localCell, $cells, true)
            || ! in_array($controlPlaneCell, $cells, true)
            || ! in_array($signatureSuffix, ['Signature', 'Context-Sig'], true)
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeIdClaim) !== 1
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeModeClaim) !== 1
            || $scopeIdClaim === $scopeModeClaim
            || in_array($scopeIdClaim, self::RESERVED_CLAIMS, true)
            || in_array($scopeModeClaim, self::RESERVED_CLAIMS, true)
        ) {
            throw new InvalidArgumentException('Invalid Wire header configuration.');
        }

        foreach ($cells as $cell) {
            if (preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $cell) !== 1) {
                throw new InvalidArgumentException('Invalid Wire cell name.');
            }
        }
    }

    public function context(): string
    {
        return $this->prefix.'-Context';
    }

    public function signature(): string
    {
        return $this->prefix.'-'.$this->signatureSuffix;
    }

    public function digest(): string
    {
        return $this->prefix.'-Content-Digest';
    }

    public function operationId(): string
    {
        return $this->prefix.'-Operation-Id';
    }

    public function idempotencyKey(): string
    {
        return $this->prefix.'-Idempotency-Key';
    }

    public function deadline(): string
    {
        return $this->prefix.'-Deadline-Remaining-Ms';
    }

    public function replayed(): string
    {
        return $this->prefix.'-Replayed';
    }

    public function contractHash(): string
    {
        return $this->prefix.'-Contract-Hash';
    }
}
